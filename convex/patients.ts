import { mutation, query, MutationCtx } from "./_generated/server";
import { Id } from "./_generated/dataModel";
import { v } from "convex/values";
import { paginationOptsValidator } from "convex/server";

const normalizeNameForIndex = (name: string) =>
    name.trim().toLowerCase().replace(/\s+/g, " ");

const normalizeNameForHash = (name: string) =>
    name.trim().toLowerCase().replace(/^(mr|mrs|ms|miss|dr|smt|shri)\.?\s+/i, "").replace(/[^a-z0-9]/g, "");

const normalizePhoneForHash = (phone: string) => {
    const digits = phone.replace(/\D/g, "");
    return digits.length >= 10 ? digits.slice(-10) : digits;
};

const stripSalutationAndCollapse = (name: string) =>
    name
        .trim()
        .toLowerCase()
        .replace(/^(mr|mrs|ms|miss|dr|smt|shri)\.?\s+/i, "")
        .replace(/[^a-z0-9\s]/g, " ")
        .replace(/\s+/g, " ")
        .trim();

const levenshteinDistance = (a: string, b: string): number => {
    if (a === b) return 0;
    const m = a.length;
    const n = b.length;
    if (m === 0) return n;
    if (n === 0) return m;
    const dp = Array.from({ length: n + 1 }, (_, j) => j);
    for (let i = 1; i <= m; i++) {
        let prev = dp[0];
        dp[0] = i;
        for (let j = 1; j <= n; j++) {
            const temp = dp[j];
            const cost = a[i - 1] === b[j - 1] ? 0 : 1;
            dp[j] = Math.min(dp[j] + 1, dp[j - 1] + 1, prev + cost);
            prev = temp;
        }
    }
    return dp[n];
};

/**
 * Matches exact/substring names or 1-2 character surname typos on the same phone
 * without merging distinct family members.
 */
export const isFuzzySamePersonName = (nameA?: string, nameB?: string): boolean => {
    const normA = normalizeNameForHash(nameA || "");
    const normB = normalizeNameForHash(nameB || "");
    if (!normA || !normB) return false;
    if (normA === normB) return true;
    if (normA.length >= 4 && normB.length >= 4 && (normA.includes(normB) || normB.includes(normA))) {
        return true;
    }

    const tokensA = stripSalutationAndCollapse(nameA || "").split(" ").filter(Boolean);
    const tokensB = stripSalutationAndCollapse(nameB || "").split(" ").filter(Boolean);
    if (tokensA.length >= 2 && tokensB.length >= 2) {
        const firstA = tokensA[0];
        const firstB = tokensB[0];
        const firstMatches =
            firstA === firstB ||
            (Math.min(firstA.length, firstB.length) >= 5 && levenshteinDistance(firstA, firstB) <= 1);
        if (firstMatches) {
            const restA = tokensA.slice(1).join("");
            const restB = tokensB.slice(1).join("");
            if (restA === restB) return true;
            if (Math.max(restA.length, restB.length) >= 5 && levenshteinDistance(restA, restB) <= 2) {
                return true;
            }
        }
    }
    return false;
};

// Deterministic 64-bit (dual 32-bit FNV-1a) hash for O(log N) indexed identity lookups.
const fnv1a64Hex = (input: string): string => {
    let h1 = 0x811c9dc5;
    let h2 = 0x01000193;
    for (let i = 0; i < input.length; i++) {
        const c = input.charCodeAt(i);
        h1 ^= c;
        h1 = Math.imul(h1, 0x01000193);
        h2 ^= (c + i) & 0xff;
        h2 = Math.imul(h2, 0x85ebca6b);
    }
    return `${(h1 >>> 0).toString(16).padStart(8, "0")}${(h2 >>> 0).toString(16).padStart(8, "0")}`;
};

const computeIdentityHash = (phone: string, name: string) =>
    fnv1a64Hex(`${normalizePhoneForHash(phone)}_${normalizeNameForHash(name)}`);

// Strip bulky/internal indexing fields before sending patient docs to clients.
const stripInternalPatientFields = <T extends Record<string, any> | null>(doc: T): T => {
    if (!doc) return doc;
    const rest = { ...doc };
    delete rest.search_terms;
    delete rest.name_lower;
    delete rest.identity_hash;
    delete rest.visit_dates_initialized;
    return rest as T;
};

// Store normalized substring tokens in the separate `patient_search` table so
// the `patients` table stays compact and `patients.listPage` has minimal DB I/O.
const buildSearchTerms = (name: string, phone: string, reference: string) => {
    const source = `${name}${phone}${reference}`.toLowerCase().replace(/[^a-z0-9]/g, "");
    const terms = new Set<string>();
    for (let start = 0; start < source.length; start++) {
        for (let end = start + 1; end <= source.length; end++) {
            terms.add(source.slice(start, end));
        }
    }
    return Array.from(terms).join(" ");
};

// Dual-write the isolated search table while keeping `patients` lean.
async function syncPatientSearch(ctx: MutationCtx, id: Id<"patients">, terms: string) {
    const existing = await ctx.db.query("patient_search")
        .withIndex("by_patient", (q) => q.eq("patient_id", id)).first();
    if (existing) await ctx.db.patch(existing._id, { search_terms: terms });
    else await ctx.db.insert("patient_search", { patient_id: id, search_terms: terms });
}

async function findPatientByReferenceAlias(ctx: MutationCtx | any, ref: string) {
    const norm = ref.trim().toUpperCase();
    const aliases = norm.startsWith("CH")
        ? [norm, `CRX${norm.slice(2)}`]
        : norm.startsWith("CRX")
            ? [norm, `CH${norm.slice(3)}`]
            : [norm];
    for (const alias of aliases) {
        const match = await ctx.db
            .query("patients")
            .withIndex("by_reference", (q: any) => q.eq("reference_number", alias))
            .first();
        if (match) return match;
    }
    return null;
}

// Create a new patient
export const create = mutation({
    args: {
        name: v.string(),
        age: v.string(),
        sex: v.union(v.literal("Male"), v.literal("Female"), v.literal("Other")),
        phone_number: v.string(),
        address: v.optional(v.string()),
        email: v.optional(v.string()),
        whatsapp_number: v.optional(v.string()),
    },
    handler: async (ctx, args) => {
        // Check if patient exists with this phone number AND matching name (including minor spelling typos)
        const cleanName = args.name.trim().toLowerCase();
        const phone10 = normalizePhoneForHash(args.phone_number);
        const candidatesByExact = await ctx.db
            .query("patients")
            .withIndex("by_phone", (q) => q.eq("phone_number", args.phone_number))
            .collect();
        const candidatesBy10 = phone10 && phone10 !== args.phone_number
            ? await ctx.db.query("patients").withIndex("by_phone", (q) => q.eq("phone_number", phone10)).collect()
            : [];
        const seenCandIds = new Set<string>();
        const candidates = [...candidatesByExact, ...candidatesBy10].filter((c) => {
            const k = String(c._id);
            if (seenCandIds.has(k)) return false;
            seenCandIds.add(k);
            return true;
        });

        const existingPatient =
            candidates.find((p) => p.name.trim().toLowerCase() === cleanName) ||
            candidates.find((p) => isFuzzySamePersonName(p.name, args.name));

        if (existingPatient) {
            const patches: Record<string, any> = {};
            const expectedNameLower = normalizeNameForIndex(existingPatient.name);
            const expectedHash = computeIdentityHash(existingPatient.phone_number, existingPatient.name);
            if (existingPatient.search_terms !== undefined) {
                patches.search_terms = undefined;
            }
            if (existingPatient.name_lower !== expectedNameLower) {
                patches.name_lower = expectedNameLower;
            }
            if (existingPatient.identity_hash !== expectedHash) {
                patches.identity_hash = expectedHash;
            }
            if (args.email && args.email.trim() && args.email.trim() !== existingPatient.email) {
                patches.email = args.email.trim();
            }
            if (args.address && args.address.trim() && !existingPatient.address) {
                patches.address = args.address.trim();
            }
            if (Object.keys(patches).length > 0) {
                await ctx.db.patch(existingPatient._id, patches);
            }
            await syncPatientSearch(ctx, existingPatient._id, buildSearchTerms(existingPatient.name, existingPatient.phone_number, existingPatient.reference_number || ""));
            return existingPatient._id;
        }

        // Use reference_counter to assign the next reference number efficiently,
        // and verify uniqueness against `by_reference` so existing IDs are never reused.
        let counter = await ctx.db
            .query("reference_counter")
            .withIndex("by_counter_id", (q) => q.eq("counter_id", 1))
            .first();

        let nextNumber: number;
        if (counter && typeof counter.current_number === "number") {
            nextNumber = counter.current_number + 1;
        } else {
            const recentPatients = await ctx.db.query("patients").order("desc").take(50);
            let maxExisting = 2; // Default starting reference
            for (const p of recentPatients) {
                if (p.reference_number) {
                    const match = p.reference_number.match(/\d+/);
                    if (match) {
                        const num = parseInt(match[0], 10);
                        if (num > maxExisting) maxExisting = num;
                    }
                }
            }
            nextNumber = maxExisting + 1;
        }

        while (await findPatientByReferenceAlias(ctx, `CRX${String(nextNumber).padStart(4, "0")}`)) {
            nextNumber++;
        }

        if (counter) {
            await ctx.db.patch(counter._id, { current_number: nextNumber });
        } else {
            await ctx.db.insert("reference_counter", { counter_id: 1, current_number: nextNumber });
        }
        const reference_number = `CRX${String(nextNumber).padStart(4, "0")}`;

        const newPatientId = await ctx.db.insert("patients", {
            reference_number,
            name: args.name,
            name_lower: normalizeNameForIndex(args.name),
            age: args.age,
            sex: args.sex,
            phone_number: args.phone_number,
            address: args.address,
            email: args.email,
            whatsapp_number: args.whatsapp_number,
            identity_hash: computeIdentityHash(args.phone_number, args.name),
            visit_dates_initialized: true,
        });
        await syncPatientSearch(ctx, newPatientId, buildSearchTerms(args.name, args.phone_number, reference_number));
        return newPatientId;
    },
});

export const getNextReferenceNumber = query({
    args: {},
    handler: async (ctx) => {
        const counter = await ctx.db
            .query("reference_counter")
            .withIndex("by_counter_id", (q) => q.eq("counter_id", 1))
            .first();

        // The counter is the source of truth once initialized. Keep the legacy
        // fallback bounded for databases created before the counter existed.
        let maxExisting = 2;
        if (!counter || typeof counter.current_number !== "number") {
            const recentPatients = await ctx.db.query("patients").order("desc").take(50);
            for (const patient of recentPatients) {
                const match = patient.reference_number?.match(/\d+/);
                if (match) maxExisting = Math.max(maxExisting, Number.parseInt(match[0], 10));
            }
        }
        let next = Math.max(maxExisting, counter?.current_number ?? 0) + 1;
        while (await findPatientByReferenceAlias(ctx, `CRX${String(next).padStart(4, "0")}`)) {
            next++;
        }
        return `CRX${String(next).padStart(4, "0")}`;
    },
});

export const migratePrefixToCRX = mutation({
    args: {},
    handler: async (ctx) => {
        const patients = await ctx.db.query("patients").collect();
        for (const p of patients) {
            if (p.reference_number && p.reference_number.startsWith("CH")) {
                const newRef = p.reference_number.replace(/^CH/i, "CRX");
                await ctx.db.patch(p._id, {
                    reference_number: newRef,
                    name_lower: normalizeNameForIndex(p.name),
                    identity_hash: computeIdentityHash(p.phone_number, p.name),
                    search_terms: undefined,
                });
                await syncPatientSearch(ctx, p._id, buildSearchTerms(p.name, p.phone_number, newRef));
            }
        }
        return true;
    },
});

// Run repeatedly with the returned cursor until done is true to strip the legacy
// multi-KB `search_terms` blob from `patients`, backfill B+ tree/hash keys, and
// populate the isolated `patient_search` table.
export const stripLegacySearchTerms = mutation({
    args: { cursor: v.optional(v.string()) },
    handler: async (ctx, args) => {
        const page = await ctx.db.query("patients").order("asc").paginate({
            numItems: 100,
            cursor: args.cursor ?? null,
        });
        let stripped = 0;
        for (const patient of page.page) {
            const expectedNameLower = normalizeNameForIndex(patient.name);
            const expectedHash = computeIdentityHash(patient.phone_number, patient.name);
            const patches: Record<string, any> = {};
            if (patient.search_terms !== undefined) {
                patches.search_terms = undefined;
                stripped++;
            }
            if (patient.name_lower !== expectedNameLower) {
                patches.name_lower = expectedNameLower;
            }
            if (patient.identity_hash !== expectedHash) {
                patches.identity_hash = expectedHash;
            }
            if (Object.keys(patches).length > 0) {
                await ctx.db.patch(patient._id, patches);
            }
            const existingSearch = await ctx.db.query("patient_search")
                .withIndex("by_patient", (q) => q.eq("patient_id", patient._id)).first();
            if (!existingSearch) {
                await ctx.db.insert("patient_search", {
                    patient_id: patient._id,
                    search_terms: buildSearchTerms(patient.name, patient.phone_number, patient.reference_number || ""),
                });
            }
        }
        return { done: page.isDone, cursor: page.continueCursor, processed: page.page.length, stripped };
    },
});

// Safe to rerun: refreshes isolated `patient_search` entries and populates
// B+ tree/hash keys while stripping legacy `search_terms` from `patients`.
export const backfillPatientSearchIndex = mutation({
    args: { cursor: v.optional(v.string()) },
    handler: async (ctx, args) => {
        const page = await ctx.db.query("patients").order("asc").paginate({
            numItems: 50,
            cursor: args.cursor ?? null,
        });
        for (const patient of page.page) {
            await ctx.db.patch(patient._id, {
                name_lower: normalizeNameForIndex(patient.name),
                identity_hash: computeIdentityHash(patient.phone_number, patient.name),
                search_terms: undefined,
            });
            await syncPatientSearch(ctx, patient._id,
                buildSearchTerms(patient.name, patient.phone_number, patient.reference_number || ""));
        }
        return { done: page.isDone, cursor: page.continueCursor, updated: page.page.length };
    },
});

export const verifyPatientSearchIndex = query({
    args: { cursor: v.optional(v.string()) },
    handler: async (ctx, args) => {
        const page = await ctx.db.query("patients").order("asc").paginate({
            numItems: 50, cursor: args.cursor ?? null,
        });
        let missing = 0;
        let outdated = 0;
        let legacyBlobs = 0;
        for (const patient of page.page) {
            if (patient.search_terms !== undefined) legacyBlobs++;
            const entry = await ctx.db.query("patient_search")
                .withIndex("by_patient", (q) => q.eq("patient_id", patient._id)).first();
            if (!entry) missing++;
            else if (entry.search_terms !== buildSearchTerms(patient.name, patient.phone_number, patient.reference_number || "")) outdated++;
        }
        return { done: page.isDone, cursor: page.continueCursor, checked: page.page.length, missing, outdated, legacyBlobs };
    },
});

export const getByPhoneAndName = query({
    args: { phone_number: v.string(), name: v.optional(v.string()) },
    handler: async (ctx, args) => {
        if (args.name && args.name.trim()) {
            const hash = computeIdentityHash(args.phone_number, args.name);
            const hashedMatch = await ctx.db
                .query("patients")
                .withIndex("by_identity_hash", (q) => q.eq("identity_hash", hash))
                .first();
            if (hashedMatch) return stripInternalPatientFields(hashedMatch);
        }

        const candidates = await ctx.db
            .query("patients")
            .withIndex("by_phone", (q) => q.eq("phone_number", args.phone_number))
            .collect();
        if (candidates.length === 0) return null;
        if (!args.name || !args.name.trim()) return stripInternalPatientFields(candidates[0]);
        const match = candidates.find((p) => isFuzzySamePersonName(p.name, args.name)) || null;
        return stripInternalPatientFields(match);
    },
});

export const getByPhoneNumber = query({
    args: { phone_number: v.string(), name: v.optional(v.string()) },
    handler: async (ctx, args) => {
        if (args.name && args.name.trim()) {
            const hash = computeIdentityHash(args.phone_number, args.name);
            const hashedMatch = await ctx.db
                .query("patients")
                .withIndex("by_identity_hash", (q) => q.eq("identity_hash", hash))
                .first();
            if (hashedMatch) return stripInternalPatientFields(hashedMatch);
        }

        const candidates = await ctx.db
            .query("patients")
            .withIndex("by_phone", (q) => q.eq("phone_number", args.phone_number))
            .collect();
        if (candidates.length === 0) return null;
        if (!args.name || !args.name.trim()) return stripInternalPatientFields(candidates[0]);
        const match = candidates.find((p) => isFuzzySamePersonName(p.name, args.name)) || candidates[0];
        return stripInternalPatientFields(match);
    },
});

export const getById = query({
    args: { id: v.id("patients") },
    handler: async (ctx, args) => {
        const doc = await ctx.db.get(args.id);
        return stripInternalPatientFields(doc);
    },
});

export const getByReference = query({
    args: { reference_number: v.string() },
    handler: async (ctx, args) => {
        const exact = await ctx.db
            .query("patients")
            .withIndex("by_reference", (q) => q.eq("reference_number", args.reference_number))
            .first();
        if (exact) return stripInternalPatientFields(exact);

        const normalized = args.reference_number.trim().toUpperCase().replace(/^CH/i, 'CRX');
        const alt1 = await ctx.db
            .query("patients")
            .withIndex("by_reference", (q) => q.eq("reference_number", normalized))
            .first();
        if (alt1) return stripInternalPatientFields(alt1);

        const chAlt = normalized.replace(/^CRX/i, 'CH');
        const alt2 = await ctx.db
            .query("patients")
            .withIndex("by_reference", (q) => q.eq("reference_number", chAlt))
            .first();
        if (alt2) return stripInternalPatientFields(alt2);

        const all = await ctx.db.query("patients").order("desc").take(100);
        const found = all.find((p) => {
            const pRef = (p.reference_number || "").trim().toUpperCase().replace(/^CH/i, 'CRX');
            return pRef === normalized;
        }) || null;
        return stripInternalPatientFields(found);
    },
});

export const getPhoneRefMap = query({
    args: { phones: v.array(v.string()) },
    handler: async (ctx, args) => {
        const uniquePhones = Array.from(
            new Set(args.phones.map((p) => p.trim()).filter(Boolean))
        ).slice(0, 100);
        const result: Record<string, string> = {};
        await Promise.all(
            uniquePhones.map(async (phone) => {
                const match = await ctx.db
                    .query("patients")
                    .withIndex("by_phone", (q) => q.eq("phone_number", phone))
                    .first();
                if (match?.reference_number) {
                    result[phone] = match.reference_number.replace(/^CH/i, "CRX");
                }
            })
        );
        return result;
    },
});

export const list = query({
    args: { limit: v.optional(v.number()) },
    handler: async (ctx, args) => {
        const limit = args.limit && args.limit > 0 ? args.limit : 100;
        const rows = await ctx.db.query("patients").order("desc").take(limit);
        return rows.map((row) => stripInternalPatientFields(row));
    },
});

export const listPage = query({
    args: { paginationOpts: paginationOptsValidator },
    handler: async (ctx, args) => {
        const page = await ctx.db.query("patients").order("desc").paginate(args.paginationOpts);
        return {
            ...page,
            page: page.page.map((row) => stripInternalPatientFields(row)),
        };
    },
});

export const search = query({
    args: {
        searchTerm: v.string(),
        limit: v.optional(v.number()),
        includeLastVisit: v.optional(v.boolean()),
    },
    handler: async (ctx, args) => {
        const limit = Math.max(1, Math.min(50, Math.floor(args.limit ?? 50)));
        const attachLastVisits = async (rows: any[]) => {
            if (!args.includeLastVisit || rows.length === 0) return rows;
            const targetRows = rows.slice(0, 15);
            const enriched = await Promise.all(
                targetRows.map(async (row) => {
                    const uhid = (row.reference_number || "").trim().toUpperCase();
                    let latestRx: any = null;
                    if (uhid) {
                        const altRef = uhid.startsWith("CH")
                            ? uhid.replace(/^CH/i, "CRX")
                            : uhid.replace(/^CRX/i, "CH");
                        const refs = altRef === uhid ? [uhid] : [uhid, altRef];
                        const hits = await Promise.all(
                            refs.map((ref) =>
                                ctx.db
                                    .query("prescriptions")
                                    .withIndex("by_reference_date", (q) => q.eq("reference_number", ref))
                                    .order("desc")
                                    .take(1)
                            )
                        );
                        latestRx = hits
                            .flat()
                            .sort((a, b) =>
                                (b.prescription_date || "").localeCompare(a.prescription_date || "")
                            )[0] || null;
                    }
                    if (!latestRx && row.phone_number) {
                        const phone10 = normalizePhoneForHash(row.phone_number);
                        if (phone10.length === 10) {
                            const byPhone = await ctx.db
                                .query("prescriptions")
                                .withIndex("by_phone_date", (q) => q.eq("phone_number", phone10))
                                .order("desc")
                                .take(1);
                            latestRx = byPhone[0] || null;
                        }
                    }
                    if (!latestRx) return row;
                    const last_visit_date =
                        latestRx.prescription_date ||
                        new Date(latestRx._creationTime).toISOString().split("T")[0];
                    return { ...row, last_visit_date };
                })
            );
            return rows.length <= 15 ? enriched : [...enriched, ...rows.slice(15)];
        };

        const rawTerm = args.searchTerm.trim();
        if (!rawTerm) {
            const recent = await ctx.db.query("patients").order("desc").take(limit);
            return await attachLastVisits(recent.map((row) => stripInternalPatientFields(row)));
        }

        const results: any[] = [];
        const seenIds = new Set<string>();
        const addRows = (rows: any[]) => {
            for (const row of rows) {
                if (!row) continue;
                const key = String(row._id);
                if (!seenIds.has(key)) {
                    seenIds.add(key);
                    results.push(stripInternalPatientFields(row));
                    if (results.length >= limit) break;
                }
            }
        };

        const upper = rawTerm.toUpperCase();
        const isExplicitRef = /^(CRX|CH)\d+$/.test(upper);
        // 1. B+ tree exact & prefix range lookup for reference numbers (CRX / CH)
        if (upper.startsWith("CRX") || upper.startsWith("CH")) {
            const byRef = await ctx.db
                .query("patients")
                .withIndex("by_reference", (q) => q.eq("reference_number", upper))
                .first();
            if (byRef) addRows([byRef]);

            if (results.length < limit) {
                const altRef = upper.startsWith("CH") ? upper.replace(/^CH/i, "CRX") : upper.replace(/^CRX/i, "CH");
                const altMatch = await ctx.db
                    .query("patients")
                    .withIndex("by_reference", (q) => q.eq("reference_number", altRef))
                    .first();
                if (altMatch) addRows([altMatch]);
            }

            if (results.length < limit && /^(CRX|CH)\d*$/.test(upper)) {
                const prefixMatches = await ctx.db
                    .query("patients")
                    .withIndex("by_reference", (q) =>
                        q.gte("reference_number", upper).lt("reference_number", `${upper}\uffff`)
                    )
                    .take(limit);
                addRows(prefixMatches);
            }
            // Only short-circuit when the query is unambiguously a UHID (e.g. CRX0115 / CH0115),
            // never for name queries starting with "CH" like "Chandan" or "Chetan".
            if (isExplicitRef && results.length > 0) return await attachLastVisits(results);
        }

        // 2. B+ tree exact & prefix range lookup for phone numbers
        const digits = rawTerm.replace(/\D/g, "");
        if (digits.length >= 10) {
            const byPhone = await ctx.db
                .query("patients")
                .withIndex("by_phone", (q) => q.eq("phone_number", digits))
                .take(limit);
            addRows(byPhone);
            if (results.length > 0) return await attachLastVisits(results);
        } else if (digits.length >= 2 && digits.length === rawTerm.replace(/[\s+-]/g, "").length) {
            const phonePrefix = await ctx.db
                .query("patients")
                .withIndex("by_phone", (q) =>
                    q.gte("phone_number", digits).lt("phone_number", `${digits}\uffff`)
                )
                .take(limit);
            addRows(phonePrefix);
            if (results.length >= limit) return await attachLastVisits(results);
        }

        // 3. B+ tree prefix range scan on normalized name (`by_name_lower`)
        const lowerTerm = normalizeNameForIndex(rawTerm);
        if (lowerTerm && !/^\d+$/.test(lowerTerm)) {
            try {
                const namePrefixMatches = await ctx.db
                    .query("patients")
                    .withIndex("by_name_lower", (q) =>
                        q.gte("name_lower", lowerTerm).lt("name_lower", `${lowerTerm}\uffff`)
                    )
                    .take(limit);
                addRows(namePrefixMatches);
            } catch {
                // Index may still be building on first deploy.
            }
        }
        if (results.length >= limit) return await attachLastVisits(results);

        // 4. Tokenized full-text prefix search (handles middle/last names)
        try {
            const nameSearch = await ctx.db
                .query("patients")
                .withSearchIndex("search_name", (q) => q.search("name", rawTerm))
                .take(limit);
            addRows(nameSearch);
        } catch {
            // Ignore transient search errors.
        }
        if (results.length >= limit) return await attachLastVisits(results);

        // 5. Isolated `patient_search` table for mid-word / mid-phone substrings
        const normalizedTerm = rawTerm.toLowerCase().replace(/[^a-z0-9]/g, "");
        if (normalizedTerm) {
            try {
                const searchHits = await ctx.db
                    .query("patient_search")
                    .withSearchIndex("search_terms", (q) => q.search("search_terms", normalizedTerm))
                    .take(limit);
                if (searchHits.length > 0) {
                    const docs = await Promise.all(searchHits.map((hit) => ctx.db.get(hit.patient_id)));
                    addRows(docs.filter(Boolean));
                }
            } catch {
                // Fall through to legacy index if isolated index is not ready.
            }

            // Legacy fallback only for older un-migrated documents while space remains
            if (results.length < limit) {
                try {
                    const indexedSubstrings = await ctx.db
                        .query("patients")
                        .withSearchIndex("search_substrings", (q) => q.search("search_terms", normalizedTerm))
                        .take(limit);
                    addRows(indexedSubstrings);
                } catch {
                    // No fallback available.
                }
            }
        }

        return await attachLastVisits(results);
    },
});

export async function syncRelatedPatientRecords(
    ctx: MutationCtx,
    params: {
        patientDoc?: any;
        oldName?: string;
        oldPhone?: string;
        referenceNumber?: string;
        name?: string;
        phone_number?: string;
        age?: string;
        sex?: "Male" | "Female" | "Other";
        address?: string;
        email?: string;
        syncAppointments?: boolean;
    }
) {
    const refRaw = (params.referenceNumber || params.patientDoc?.reference_number || "").trim();
    const refNorm = refRaw.toUpperCase().replace(/^CH/i, "CRX");
    const refAliases = refNorm
        ? Array.from(new Set([refRaw, refNorm, refNorm.replace(/^CRX/i, "CH")].filter(Boolean)))
        : [];
    const oldName = (params.oldName || params.patientDoc?.name || "").trim();
    const oldPhoneRaw = (params.oldPhone || params.patientDoc?.phone_number || "").trim();
    const oldPhone10 = normalizePhoneForHash(oldPhoneRaw);

    const nextName = (params.name ?? params.patientDoc?.name ?? "").trim();
    const nextPhoneRaw = (params.phone_number ?? params.patientDoc?.phone_number ?? "").trim();
    const nextPhone10 = normalizePhoneForHash(nextPhoneRaw) || nextPhoneRaw;
    const nextAge = params.age !== undefined ? String(params.age).trim() : (params.patientDoc?.age !== undefined ? String(params.patientDoc.age).trim() : undefined);
    const nextSex = params.sex ?? params.patientDoc?.sex;
    const nextAddress = params.address !== undefined ? params.address : params.patientDoc?.address;
    const nextEmail = params.email !== undefined ? params.email : params.patientDoc?.email;

    // 1. Update all prescriptions (active + all past prescriptions) belonging to this patient
    const rxMap = new Map<string, any>();
    for (const alias of refAliases) {
        const byRef = await ctx.db
            .query("prescriptions")
            .withIndex("by_reference", (q) => q.eq("reference_number", alias))
            .collect();
        for (const rx of byRef) {
            rxMap.set(String(rx._id), rx);
        }
    }

    const phoneQueries = Array.from(new Set([oldPhoneRaw, oldPhone10, nextPhoneRaw, nextPhone10].filter(Boolean)));
    for (const ph of phoneQueries) {
        const byPhone = await ctx.db
            .query("prescriptions")
            .withIndex("by_phone", (q) => q.eq("phone_number", ph))
            .collect();
        for (const rx of byPhone) {
            const rxRef = (rx.reference_number || "").trim().toUpperCase().replace(/^CH/i, "CRX");
            if (refNorm && rxRef && rxRef !== refNorm) continue;
            const matchesName =
                (oldName && isFuzzySamePersonName(rx.patient_name, oldName)) ||
                (nextName && isFuzzySamePersonName(rx.patient_name, nextName));
            if (matchesName || (refNorm && rxRef === refNorm)) {
                rxMap.set(String(rx._id), rx);
            }
        }
    }

    for (const rx of rxMap.values()) {
        const rxPatch: Record<string, any> = {};
        if (nextName && rx.patient_name !== nextName) rxPatch.patient_name = nextName;
        if (nextPhone10 && rx.phone_number !== nextPhone10) rxPatch.phone_number = nextPhone10;
        if (nextAge && nextAge !== "0" && rx.age !== nextAge) rxPatch.age = nextAge;
        if (nextSex && rx.sex !== nextSex) rxPatch.sex = nextSex;
        if (nextEmail !== undefined && rx.email !== nextEmail) rxPatch.email = nextEmail;
        if (refNorm && !rx.reference_number) rxPatch.reference_number = refNorm;
        if (Object.keys(rxPatch).length > 0) {
            await ctx.db.patch(rx._id, rxPatch);
        }
    }

    // 2. Update matching opd_queue entries
    const patientIdStr = params.patientDoc?._id ? String(params.patientDoc._id) : undefined;
    const recentQueue = await ctx.db.query("opd_queue").order("desc").take(250);
    for (const qItem of recentQueue) {
        const qRef = (qItem.uhid || "").trim().toUpperCase().replace(/^CH/i, "CRX");
        const qPhone10 = normalizePhoneForHash(qItem.phone || "");
        const matchesPatientId = patientIdStr && qItem.patientId && String(qItem.patientId) === patientIdStr;
        const matchesRef = Boolean(refNorm && qRef && qRef === refNorm);
        const matchesPhoneAndName =
            Boolean(oldPhone10 && qPhone10 === oldPhone10) &&
            ((oldName && isFuzzySamePersonName(qItem.name, oldName)) ||
                (nextName && isFuzzySamePersonName(qItem.name, nextName)));
        if (!matchesPatientId && !matchesRef && !matchesPhoneAndName) continue;

        const qPatch: Record<string, any> = {};
        if (nextName && qItem.name !== nextName) qPatch.name = nextName;
        if (nextPhone10 && qItem.phone !== nextPhone10) qPatch.phone = nextPhone10;
        if (nextAge && nextAge !== "0" && qItem.age !== nextAge) qPatch.age = nextAge;
        if (nextSex && qItem.sex !== nextSex) qPatch.sex = nextSex;
        if (nextAddress !== undefined && qItem.address !== nextAddress) qPatch.address = nextAddress;
        if (nextEmail !== undefined && qItem.email !== nextEmail) qPatch.email = nextEmail;
        if (Object.keys(qPatch).length > 0) {
            qPatch.updated_at = Date.now();
            await ctx.db.patch(qItem._id, qPatch);
        }
    }

    // 3. Optionally update appointments (when edited from Patients directory)
    if (params.syncAppointments) {
        for (const ph of phoneQueries) {
            const appts = await ctx.db
                .query("appointments")
                .withIndex("by_phone", (q) => q.eq("phone", ph))
                .collect();
            for (const appt of appts) {
                const matchesName =
                    (oldName && isFuzzySamePersonName(appt.name, oldName)) ||
                    (nextName && isFuzzySamePersonName(appt.name, nextName));
                if (!matchesName) continue;
                const aPatch: Record<string, any> = {};
                if (nextName && appt.name !== nextName) aPatch.name = nextName;
                if (nextPhone10 && appt.phone !== nextPhone10) aPatch.phone = nextPhone10;
                if (nextAge && nextAge !== "0" && String(appt.age ?? "") !== nextAge) aPatch.age = nextAge;
                if (nextAddress !== undefined && appt.address !== nextAddress) aPatch.address = nextAddress;
                if (Object.keys(aPatch).length > 0) {
                    aPatch.updated_at = Date.now();
                    await ctx.db.patch(appt._id, aPatch);
                }
            }
        }
    }
}

export async function syncPatientFromAppointmentUpdate(
    ctx: MutationCtx,
    params: {
        appointmentId: string;
        oldName?: string;
        oldPhone?: string;
        name?: string;
        phone?: string;
        age?: string;
        sex?: "Male" | "Female" | "Other";
        address?: string;
        doctor_name?: string;
        time?: string;
    }
) {
    const oldName = (params.oldName || "").trim();
    const oldPhoneRaw = (params.oldPhone || "").trim();
    const oldPhone10 = normalizePhoneForHash(oldPhoneRaw);

    const nextName = (params.name ?? params.oldName ?? "").trim();
    const nextPhoneRaw = (params.phone ?? params.oldPhone ?? "").trim();
    const nextPhone10 = normalizePhoneForHash(nextPhoneRaw) || nextPhoneRaw;
    const nextAge = params.age !== undefined ? String(params.age).trim() : undefined;

    const recentQueue = await ctx.db.query("opd_queue").order("desc").take(250);
    const linkedQueueItems = recentQueue.filter(
        (q) =>
            q.appointmentId === params.appointmentId ||
            q.queue_id === `appointment_${params.appointmentId}` ||
            q.queue_id === `opd_wa_${params.appointmentId}`
    );

    let linkedPatientId: string | undefined;
    let linkedUhid: string | undefined;
    for (const qItem of linkedQueueItems) {
        if (!linkedPatientId && qItem.patientId) linkedPatientId = String(qItem.patientId);
        if (!linkedUhid && qItem.uhid) linkedUhid = String(qItem.uhid).trim();
        const qPatch: Record<string, any> = {};
        if (nextName && qItem.name !== nextName) qPatch.name = nextName;
        if (nextPhone10 && qItem.phone !== nextPhone10) qPatch.phone = nextPhone10;
        if (nextAge && nextAge !== "0" && qItem.age !== nextAge) qPatch.age = nextAge;
        if (params.sex && qItem.sex !== params.sex) qPatch.sex = params.sex;
        if (params.address !== undefined && qItem.address !== params.address) qPatch.address = params.address;
        if (params.doctor_name && qItem.doctor !== params.doctor_name) qPatch.doctor = params.doctor_name;
        if (params.time && qItem.time !== params.time) qPatch.time = params.time;
        if (Object.keys(qPatch).length > 0) {
            qPatch.updated_at = Date.now();
            await ctx.db.patch(qItem._id, qPatch);
        }
    }

    let patientDoc: any = null;
    if (linkedPatientId) {
        try {
            patientDoc = await ctx.db.get(linkedPatientId as Id<"patients">);
        } catch {}
    }
    if (!patientDoc && linkedUhid) {
        patientDoc = await findPatientByReferenceAlias(ctx, linkedUhid);
    }
    if (!patientDoc) {
        const phoneLookups = Array.from(new Set([oldPhoneRaw, oldPhone10, nextPhoneRaw, nextPhone10].filter(Boolean)));
        for (const ph of phoneLookups) {
            const cands = await ctx.db.query("patients").withIndex("by_phone", (q) => q.eq("phone_number", ph)).collect();
            patientDoc =
                cands.find((p) => oldName && isFuzzySamePersonName(p.name, oldName)) ||
                cands.find((p) => nextName && isFuzzySamePersonName(p.name, nextName)) ||
                null;
            if (patientDoc) break;
        }
    }

    if (patientDoc) {
        const pPatch: Record<string, any> = {};
        const finalName = nextName || patientDoc.name;
        const finalPhone = nextPhone10 || patientDoc.phone_number;
        if (nextName && patientDoc.name !== nextName) pPatch.name = nextName;
        if (nextPhone10 && patientDoc.phone_number !== nextPhone10) pPatch.phone_number = nextPhone10;
        if (nextAge && nextAge !== "0" && patientDoc.age !== nextAge) pPatch.age = nextAge;
        if (params.sex && patientDoc.sex !== params.sex) pPatch.sex = params.sex;
        if (params.address !== undefined && patientDoc.address !== params.address) pPatch.address = params.address;
        if (Object.keys(pPatch).length > 0) {
            pPatch.name_lower = normalizeNameForIndex(finalName);
            pPatch.identity_hash = computeIdentityHash(finalPhone, finalName);
            pPatch.search_terms = undefined;
            await ctx.db.patch(patientDoc._id, pPatch);
            await syncPatientSearch(
                ctx,
                patientDoc._id,
                buildSearchTerms(finalName, finalPhone, patientDoc.reference_number || "")
            );
            patientDoc = await ctx.db.get(patientDoc._id);
        }
    }

    await syncRelatedPatientRecords(ctx, {
        patientDoc,
        oldName,
        oldPhone: oldPhoneRaw,
        referenceNumber: patientDoc?.reference_number || linkedUhid,
        name: nextName,
        phone_number: nextPhone10,
        age: nextAge,
        sex: params.sex,
        address: params.address,
        syncAppointments: false,
    });
}

export const update = mutation({
    args: {
        id: v.id("patients"),
        name: v.optional(v.string()),
        age: v.optional(v.string()),
        sex: v.optional(v.union(v.literal("Male"), v.literal("Female"), v.literal("Other"))),
        phone_number: v.optional(v.string()),
        address: v.optional(v.string()),
        email: v.optional(v.string()),
        whatsapp_number: v.optional(v.string()),
    },
    handler: async (ctx, args) => {
        const { id, ...updates } = args;
        const current = await ctx.db.get(id);
        if (!current) return null;
        const nextName = updates.name ?? current.name;
        const nextPhone = updates.phone_number ?? current.phone_number;
        await ctx.db.patch(id, {
            ...updates,
            name_lower: normalizeNameForIndex(nextName),
            identity_hash: computeIdentityHash(nextPhone, nextName),
            search_terms: undefined,
        });
        await syncPatientSearch(ctx, id, buildSearchTerms(nextName, nextPhone, current.reference_number || ""));
        const updated = await ctx.db.get(id);
        await syncRelatedPatientRecords(ctx, {
            patientDoc: updated || current,
            oldName: current.name,
            oldPhone: current.phone_number,
            referenceNumber: current.reference_number,
            name: updates.name,
            phone_number: updates.phone_number,
            age: updates.age,
            sex: updates.sex,
            address: updates.address,
            email: updates.email,
            syncAppointments: true,
        });
        return stripInternalPatientFields(updated);
    },
});

export const remove = mutation({
    args: { id: v.id("patients") },
    handler: async (ctx, args) => {
        const entry = await ctx.db.query("patient_search")
            .withIndex("by_patient", (q) => q.eq("patient_id", args.id)).first();
        if (entry) await ctx.db.delete(entry._id);
        await ctx.db.delete(args.id);
    },
});

export const consolidateDuplicates = mutation({
    args: {
        targetId: v.id("patients"),
        sourceIds: v.array(v.id("patients")),
        name: v.optional(v.string()),
        phone_number: v.optional(v.string()),
        age: v.optional(v.string()),
        sex: v.optional(v.union(v.literal("Male"), v.literal("Female"), v.literal("Other"))),
        address: v.optional(v.string()),
    },
    handler: async (ctx, args) => {
        const target = await ctx.db.get(args.targetId);
        if (!target) throw new Error("Target patient not found");

        const targetRef = target.reference_number;
        const nextName = args.name ?? target.name;
        const nextPhone = args.phone_number ?? target.phone_number;
        const nextAge = args.age ?? target.age;
        const nextSex = args.sex ?? target.sex;
        const nextAddress = args.address ?? target.address;

        const mergedSourceRefs: string[] = [];
        const allBills = await ctx.db.query("bills").collect();
        const allOpd = await ctx.db.query("opd_queue").collect();

        for (const sourceId of args.sourceIds) {
            if (String(sourceId) === String(args.targetId)) continue;
            const src = await ctx.db.get(sourceId);
            if (!src) continue;
            const srcRef = src.reference_number;
            if (srcRef) mergedSourceRefs.push(srcRef);

            if (srcRef) {
                const srcRx = await ctx.db
                    .query("prescriptions")
                    .withIndex("by_reference", (q) => q.eq("reference_number", srcRef))
                    .collect();
                for (const rx of srcRx) {
                    await ctx.db.patch(rx._id, {
                        reference_number: targetRef,
                        patient_name: nextName,
                        phone_number: nextPhone,
                        age: nextAge,
                        sex: nextSex,
                    });
                }
            }

            for (const bill of allBills) {
                if (bill.patient_id === String(sourceId) || (srcRef && bill.reference_number === srcRef)) {
                    await ctx.db.patch(bill._id, {
                        patient_id: String(args.targetId),
                        reference_number: targetRef,
                    });
                }
            }

            for (const qItem of allOpd) {
                if (qItem.patientId === String(sourceId) || (srcRef && qItem.uhid === srcRef)) {
                    await ctx.db.patch(qItem._id, {
                        patientId: String(args.targetId),
                        uhid: targetRef,
                        name: nextName,
                        age: nextAge,
                        sex: nextSex,
                        phone: nextPhone,
                        address: nextAddress,
                        updated_at: Date.now(),
                    });
                }
            }

            const searchEntry = await ctx.db.query("patient_search")
                .withIndex("by_patient", (q) => q.eq("patient_id", sourceId)).first();
            if (searchEntry) await ctx.db.delete(searchEntry._id);
            await ctx.db.delete(sourceId);
        }

        const targetRx = await ctx.db
            .query("prescriptions")
            .withIndex("by_reference", (q) => q.eq("reference_number", targetRef))
            .collect();
        const uniqueDates = Array.from(new Set(
            targetRx
                .map((r) => r.prescription_date || new Date(r._creationTime).toISOString().split("T")[0])
                .filter(Boolean)
        )).sort().reverse();

        await ctx.db.patch(args.targetId, {
            name: nextName,
            name_lower: normalizeNameForIndex(nextName),
            phone_number: nextPhone,
            age: nextAge,
            sex: nextSex,
            address: nextAddress,
            identity_hash: computeIdentityHash(nextPhone, nextName),
            search_terms: undefined,
            ...(uniqueDates[0] ? { last_visit_date: uniqueDates[0] } : {}),
            ...(uniqueDates[1] ? { previous_visit_date: uniqueDates[1] } : {}),
        });
        await syncPatientSearch(ctx, args.targetId, buildSearchTerms(nextName, nextPhone, targetRef));

        const updatedTarget = await ctx.db.get(args.targetId);
        await syncRelatedPatientRecords(ctx, {
            patientDoc: updatedTarget || target,
            oldName: target.name,
            oldPhone: target.phone_number,
            referenceNumber: targetRef,
            name: nextName,
            phone_number: nextPhone,
            age: nextAge,
            sex: nextSex,
            address: nextAddress,
            syncAppointments: true,
        });

        return {
            targetId: String(args.targetId),
            targetRef,
            mergedSourceRefs,
            prescriptionCount: targetRx.length,
        };
    },
});

export const repairLaxmiAndKajal = mutation({
    args: {},
    handler: async (ctx) => {
        // 1. Ensure Laxmi Meshram is CRX0170
        const patient170 = await ctx.db
            .query("patients")
            .withIndex("by_reference", (q) => q.eq("reference_number", "CRX0170"))
            .first();

        let laxmiId = patient170?._id;
        if (patient170) {
            await ctx.db.patch(patient170._id, {
                name: "laxmi meshram",
                age: "19",
                sex: "Female",
                phone_number: "9322782585",
                address: "pulgaon",
                reference_number: "CRX0170",
            });
        } else {
            laxmiId = await ctx.db.insert("patients", {
                name: "laxmi meshram",
                age: "19",
                sex: "Female",
                phone_number: "9322782585",
                address: "pulgaon",
                reference_number: "CRX0170",
            });
        }

        // 2. Ensure Kajal Meshram is CRX0188
        const patient188 = await ctx.db
            .query("patients")
            .withIndex("by_reference", (q) => q.eq("reference_number", "CRX0188"))
            .first();

        let kajalId = patient188?._id;
        if (patient188) {
            await ctx.db.patch(patient188._id, {
                name: "kajal meshram",
                age: "24",
                sex: "Female",
                phone_number: "9322782585",
                address: "pulgaon",
                reference_number: "CRX0188",
            });
        } else {
            kajalId = await ctx.db.insert("patients", {
                name: "kajal meshram",
                age: "24",
                sex: "Female",
                phone_number: "9322782585",
                address: "pulgaon",
                reference_number: "CRX0188",
            });
        }

        // 3. Ensure reference counter is at least 188
        const counter = await ctx.db
            .query("reference_counter")
            .withIndex("by_counter_id", (q) => q.eq("counter_id", 1))
            .first();
        if (counter) {
            if (counter.current_number < 188) {
                await ctx.db.patch(counter._id, { current_number: 188 });
            }
        } else {
            await ctx.db.insert("reference_counter", { counter_id: 1, current_number: 188 });
        }

        // 4. Update OPD Queue items
        const allOpd = await ctx.db.query("opd_queue").collect();
        for (const item of allOpd) {
            const cleanName = (item.name || "").trim().toLowerCase();
            const cleanPhone = (item.phone || "").replace(/\D/g, "").slice(-10);
            if (cleanPhone === "9322782585") {
                if (cleanName.includes("laxmi")) {
                    await ctx.db.patch(item._id, {
                        name: "laxmi meshram",
                        uhid: "CRX0170",
                        patientId: laxmiId,
                    });
                } else if (cleanName.includes("kajal")) {
                    await ctx.db.patch(item._id, {
                        name: "kajal meshram",
                        uhid: "CRX0188",
                        patientId: kajalId,
                    });
                }
            }
        }

        // 5. Update Appointments
        const allAppts = await ctx.db.query("appointments").collect();
        for (const appt of allAppts) {
            const cleanName = (appt.name || "").trim().toLowerCase();
            const cleanPhone = (appt.phone || "").replace(/\D/g, "").slice(-10);
            if (cleanPhone === "9322782585") {
                if (cleanName.includes("kajal")) {
                    await ctx.db.patch(appt._id, {
                        name: "kajal meshram",
                        age: 24,
                    });
                }
            }
        }

        return { success: true, laxmiId, kajalId };
    },
});

export const repairCrx1376AndCrx1460 = mutation({
    args: {},
    handler: async (ctx) => {
        const isPrathna = (name?: string, phone?: string) => {
            const n = (name || "").trim().toLowerCase();
            const p = normalizePhoneForHash(phone || "");
            return p === "9834645332" || (n.includes("prathna") && n.includes("kamb"));
        };
        const isDeepa = (name?: string, phone?: string) => {
            const n = (name || "").trim().toLowerCase();
            const p = normalizePhoneForHash(phone || "");
            return p === "8390965239" || p === "9390965239" || (n.includes("deepa") && n.includes("fating"));
        };

        const allPatients = await ctx.db.query("patients").collect();
        const prathnaRows = allPatients.filter((p) => isPrathna(p.name, p.phone_number));
        const deepaRows = allPatients.filter((p) => isDeepa(p.name, p.phone_number));
        const unexpected = allPatients.filter((p) => {
            const r = (p.reference_number || "").trim().toUpperCase().replace(/^CH/, "CRX");
            return (r === "CRX1376" || r === "CRX1460") && !isPrathna(p.name, p.phone_number) && !isDeepa(p.name, p.phone_number);
        });
        if (unexpected.length > 0) {
            throw new Error(`Unexpected third patient on CRX1376/CRX1460: ${unexpected[0].name}`);
        }

        // 1. Switch Prathna Kambale from CRX1376 -> CRX1460
        let prathnaId: any = null;
        for (const [idx, row] of prathnaRows.entries()) {
            if (idx === 0) {
                prathnaId = row._id;
                await ctx.db.patch(prathnaId, {
                    reference_number: "CRX1460",
                    name_lower: normalizeNameForIndex(row.name),
                    identity_hash: computeIdentityHash(row.phone_number, row.name),
                });
                await syncPatientSearch(ctx, prathnaId, buildSearchTerms(row.name, row.phone_number, "CRX1460"));
            } else {
                const sEntry = await ctx.db.query("patient_search").withIndex("by_patient", (q) => q.eq("patient_id", row._id)).first();
                if (sEntry) await ctx.db.delete(sEntry._id);
                await ctx.db.delete(row._id);
            }
        }

        // 2. Consolidate Deepa Fating onto CRX1376
        const primaryDeepa =
            deepaRows.find((p) => normalizePhoneForHash(p.phone_number) === "8390965239") ||
            deepaRows[0] ||
            null;

        let deepaId: any = null;
        if (primaryDeepa) {
            deepaId = primaryDeepa._id;
            const deepaPhone = normalizePhoneForHash(primaryDeepa.phone_number) === "8390965239"
                ? "8390965239"
                : primaryDeepa.phone_number;
            await ctx.db.patch(deepaId, {
                reference_number: "CRX1376",
                phone_number: deepaPhone,
                name_lower: normalizeNameForIndex(primaryDeepa.name),
                identity_hash: computeIdentityHash(deepaPhone, primaryDeepa.name),
            });
            await syncPatientSearch(ctx, deepaId, buildSearchTerms(primaryDeepa.name, deepaPhone, "CRX1376"));

            for (const row of deepaRows) {
                if (row._id === deepaId) continue;
                const sEntry = await ctx.db.query("patient_search").withIndex("by_patient", (q) => q.eq("patient_id", row._id)).first();
                if (sEntry) await ctx.db.delete(sEntry._id);
                await ctx.db.delete(row._id);
            }
        }

        // 3. Repoint OPD queue, prescriptions, bills, and IPD records
        const allOpd = await ctx.db.query("opd_queue").collect();
        for (const item of allOpd) {
            const ref = (item.uhid || "").trim().toUpperCase().replace(/^CH/, "CRX");
            if (prathnaId && ((item.patientId && item.patientId === String(prathnaId)) || (ref === "CRX1376" && isPrathna(item.name, item.phone)))) {
                await ctx.db.patch(item._id, { uhid: "CRX1460", patientId: String(prathnaId) });
            } else if ((ref === "CRX1460" || ref === "CRX1376") && isDeepa(item.name, item.phone)) {
                await ctx.db.patch(item._id, { uhid: "CRX1376", ...(deepaId ? { patientId: String(deepaId) } : {}) });
            }
        }

        const allRx = await ctx.db.query("prescriptions").collect();
        const deepaOpd = allOpd.find((item) => isDeepa(item.name, item.phone) && item.registeredAt?.startsWith("2026-12-15"));
        for (const rx of allRx) {
            const ref = (rx.reference_number || "").trim().toUpperCase().replace(/^CH/, "CRX");
            if (ref === "CRX1376" && isPrathna(rx.patient_name, rx.phone_number)) {
                await ctx.db.patch(rx._id, { reference_number: "CRX1460" });
            } else if ((ref === "CRX1460" || ref === "CRX1376") && isDeepa(rx.patient_name, rx.phone_number)) {
                const patch: Record<string, any> = { reference_number: "CRX1376" };
                if (rx.prescription_date === "2026-12-15") {
                    if (deepaOpd?.doctor) patch.doctor_name = deepaOpd.doctor;
                    if (deepaOpd?.queue_id && !rx.opd_visit_id) patch.opd_visit_id = deepaOpd.queue_id;
                }
                await ctx.db.patch(rx._id, patch);
            }
        }

        const allBills = await ctx.db.query("bills").collect();
        for (const bill of allBills) {
            const ref = (bill.reference_number || "").trim().toUpperCase().replace(/^CH/, "CRX");
            if (prathnaId && bill.patient_id === String(prathnaId)) {
                await ctx.db.patch(bill._id, { reference_number: "CRX1460" });
            } else if (deepaId && (ref === "CRX1460" || bill.patient_id === String(deepaId) || deepaRows.some((r) => String(r._id) === bill.patient_id))) {
                await ctx.db.patch(bill._id, { reference_number: "CRX1376", patient_id: String(deepaId) });
            }
        }

        const counter = await ctx.db
            .query("reference_counter")
            .withIndex("by_counter_id", (q) => q.eq("counter_id", 1))
            .first();
        if (counter && counter.current_number < 1460) {
            await ctx.db.patch(counter._id, { current_number: 1460 });
        }

        return { success: true, deepaId, prathnaId };
    },
});
