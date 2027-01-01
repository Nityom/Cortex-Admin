import { v } from "convex/values";
import { mutation, MutationCtx } from "./_generated/server";
import { Id } from "./_generated/dataModel";

const normalizeNameForIndex = (name: string) =>
    name.trim().toLowerCase().replace(/\s+/g, " ");

const normalizeNameForHash = (name: string) =>
    name
        .trim()
        .toLowerCase()
        .replace(/^(mr|mrs|ms|miss|dr|smt|shri)\.?\s+/i, "")
        .replace(/[^a-z0-9]/g, "");

const normalizePhone10 = (phone?: string | null): string => {
    const digits = (phone || "").replace(/\D/g, "");
    return digits.length >= 10 ? digits.slice(-10) : digits;
};

const isZeroPhone = (phone10: string) => !phone10 || /^0+$/.test(phone10);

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
    fnv1a64Hex(`${normalizePhone10(phone)}_${normalizeNameForHash(name)}`);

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

const getRefAliases = (ref?: string | null): string[] => {
    const norm = (ref || "").trim().toUpperCase();
    if (!norm) return [];
    if (norm.startsWith("CH")) return [norm, `CRX${norm.slice(2)}`];
    if (norm.startsWith("CRX")) return [norm, `CH${norm.slice(3)}`];
    return [norm];
};

const namesLookCompatible = (a?: string | null, b?: string | null): boolean => {
    const na = normalizeNameForHash(a || "");
    const nb = normalizeNameForHash(b || "");
    if (!na || !nb) return false;
    return na === nb || na.includes(nb) || nb.includes(na);
};

async function syncPatientSearch(ctx: MutationCtx, id: Id<"patients">, terms: string) {
    const existing = await ctx.db
        .query("patient_search")
        .withIndex("by_patient", (q) => q.eq("patient_id", id))
        .first();
    if (existing) await ctx.db.patch(existing._id, { search_terms: terms });
    else await ctx.db.insert("patient_search", { patient_id: id, search_terms: terms });
}

/**
 * Reconciles a batch of MySQL patients (from Dec 11-12 Hostinger backup) against Convex `patients`.
 * Existing Convex patients are reused; genuinely new patients keep their MySQL CRX if free,
 * or receive the next unique CRX from `reference_counter` if another patient already holds it.
 */
export const reconcilePatientsBatch = mutation({
    args: {
        patients: v.array(
            v.object({
                mysql_id: v.string(),
                mysql_ref: v.string(),
                name: v.string(),
                age: v.string(),
                sex: v.union(v.literal("Male"), v.literal("Female"), v.literal("Other")),
                phone_number: v.string(),
                address: v.optional(v.string()),
                email: v.optional(v.string()),
                whatsapp_number: v.optional(v.string()),
                visit_dates: v.array(v.string()),
                preferred_existing_ref: v.optional(v.string()),
            })
        ),
    },
    handler: async (ctx, args) => {
        const allPatients = await ctx.db.query("patients").collect();
        const byId = new Map<string, any>();
        const byRef = new Map<string, any>();
        const byPhoneName = new Map<string, any>();
        const byZeroPhoneNameAgeSex = new Map<string, any>();

        let maxCrx = 0;
        const indexPatient = (doc: any) => {
            byId.set(String(doc._id), doc);
            for (const alias of getRefAliases(doc.reference_number)) {
                if (!byRef.has(alias)) byRef.set(alias, doc);
                const m = alias.match(/\d+/);
                if (m) maxCrx = Math.max(maxCrx, parseInt(m[0], 10));
            }
            const p10 = normalizePhone10(doc.phone_number);
            const nKey = normalizeNameForIndex(doc.name || "");
            if (!isZeroPhone(p10) && nKey) {
                byPhoneName.set(`${p10}|${nKey}`, doc);
            } else if (nKey) {
                byZeroPhoneNameAgeSex.set(`${nKey}|${doc.age || ""}|${doc.sex || ""}`, doc);
            }
        };
        for (const p of allPatients) indexPatient(p);

        let counter = await ctx.db
            .query("reference_counter")
            .withIndex("by_counter_id", (q) => q.eq("counter_id", 1))
            .first();
        let nextNum = Math.max(counter?.current_number || 0, maxCrx);

        const allocateFreeCrx = (preferredRef?: string): string => {
            const norm = (preferredRef || "").trim().toUpperCase();
            if (norm) {
                const taken = getRefAliases(norm).some((a) => byRef.has(a));
                if (!taken) {
                    const m = norm.match(/\d+/);
                    if (m) nextNum = Math.max(nextNum, parseInt(m[0], 10));
                    return norm;
                }
            }
            nextNum++;
            while (
                getRefAliases(`CRX${String(nextNum).padStart(4, "0")}`).some((a) => byRef.has(a))
            ) {
                nextNum++;
            }
            return `CRX${String(nextNum).padStart(4, "0")}`;
        };

        const mapping: Record<
            string,
            { convexId: string; reference_number: string; action: "matched" | "created"; originalRef: string }
        > = {};

        for (const item of args.patients) {
            let match: any = null;

            if (item.preferred_existing_ref) {
                for (const alias of getRefAliases(item.preferred_existing_ref)) {
                    if (byRef.has(alias)) {
                        match = byRef.get(alias);
                        break;
                    }
                }
            }

            if (!match && !item.mysql_id.startsWith("pat_")) {
                match = byId.get(item.mysql_id) || null;
            }

            if (!match && item.mysql_ref) {
                for (const alias of getRefAliases(item.mysql_ref)) {
                    const candidate = byRef.get(alias);
                    if (candidate && (namesLookCompatible(candidate.name, item.name) || !item.mysql_id.startsWith("pat_"))) {
                        match = candidate;
                        break;
                    }
                }
            }

            if (!match) {
                const p10 = normalizePhone10(item.phone_number);
                const nKey = normalizeNameForIndex(item.name);
                if (!isZeroPhone(p10) && nKey) {
                    match = byPhoneName.get(`${p10}|${nKey}`) || null;
                } else if (nKey) {
                    match = byZeroPhoneNameAgeSex.get(`${nKey}|${item.age || ""}|${item.sex || ""}`) || null;
                }
            }

            if (match) {
                const mergedDates = Array.from(
                    new Set(
                        [match.last_visit_date, match.previous_visit_date, ...item.visit_dates].filter(
                            (d): d is string => Boolean(d)
                        )
                    )
                )
                    .sort((a, b) => b.localeCompare(a))
                    .slice(0, 2);

                const patches: Record<string, any> = {};
                if (mergedDates[0] && mergedDates[0] !== match.last_visit_date) {
                    patches.last_visit_date = mergedDates[0];
                }
                if (mergedDates[1] && mergedDates[1] !== match.previous_visit_date) {
                    patches.previous_visit_date = mergedDates[1];
                }
                if (Object.keys(patches).length > 0) {
                    await ctx.db.patch(match._id, patches);
                }

                mapping[item.mysql_id] = {
                    convexId: String(match._id),
                    reference_number: match.reference_number,
                    action: "matched",
                    originalRef: item.mysql_ref,
                };
                continue;
            }

            const assignedRef = allocateFreeCrx(item.mysql_ref);
            const sortedDates = Array.from(new Set(item.visit_dates.filter(Boolean))).sort((a, b) =>
                b.localeCompare(a)
            );
            const newId = await ctx.db.insert("patients", {
                reference_number: assignedRef,
                name: item.name,
                name_lower: normalizeNameForIndex(item.name),
                age: item.age || "0",
                sex: item.sex,
                phone_number: item.phone_number,
                ...(item.address ? { address: item.address } : {}),
                ...(item.email ? { email: item.email } : {}),
                ...(item.whatsapp_number ? { whatsapp_number: item.whatsapp_number } : {}),
                identity_hash: computeIdentityHash(item.phone_number, item.name),
                ...(sortedDates[0] ? { last_visit_date: sortedDates[0] } : {}),
                ...(sortedDates[1] ? { previous_visit_date: sortedDates[1] } : {}),
                visit_dates_initialized: true,
            });
            await syncPatientSearch(ctx, newId, buildSearchTerms(item.name, item.phone_number, assignedRef));

            const createdDoc = {
                _id: newId,
                reference_number: assignedRef,
                name: item.name,
                phone_number: item.phone_number,
            };
            indexPatient(createdDoc);

            mapping[item.mysql_id] = {
                convexId: String(newId),
                reference_number: assignedRef,
                action: "created",
                originalRef: item.mysql_ref,
            };
        }

        if (counter) {
            if (nextNum > (counter.current_number || 0)) {
                await ctx.db.patch(counter._id, { current_number: nextNum });
            }
        } else if (nextNum > 0) {
            await ctx.db.insert("reference_counter", { counter_id: 1, current_number: nextNum });
        }

        return { mapping, nextCounter: nextNum };
    },
});

/**
 * Idempotently imports missing OPD queue, prescriptions, bills, appointments, and medicine sales for a target date.
 */
export const importDayRecords = mutation({
    args: {
        date: v.string(),
        appointments: v.array(v.any()),
        opdQueue: v.array(v.any()),
        prescriptions: v.array(v.any()),
        bills: v.array(v.any()),
        medicineSales: v.array(v.any()),
    },
    handler: async (ctx, args) => {
        const stats = {
            appointmentsInserted: 0,
            appointmentsUpdated: 0,
            opdInserted: 0,
            rxInserted: 0,
            billsInserted: 0,
            medSalesInserted: 0,
        };

        // 1. Appointments for date
        const existingAppts = await ctx.db
            .query("appointments")
            .withIndex("by_date", (q) => q.eq("date", args.date))
            .collect();
        const apptKey = (a: any) =>
            `${normalizeNameForIndex(a.name || a.full_name || "")}|${normalizePhone10(a.phone)}|${a.time || a.appointment_time || ""}`;
        const existingApptByKey = new Map<string, any>();
        for (const a of existingAppts) existingApptByKey.set(apptKey(a), a);

        const apptIdMap = new Map<string, string>();
        for (const a of args.appointments) {
            const key = apptKey(a.doc);
            const found = existingApptByKey.get(key);
            if (found) {
                apptIdMap.set(a.mysql_id, String(found._id));
                if (a.doc.status && found.status !== a.doc.status && a.doc.status === "CANCELLED") {
                    await ctx.db.patch(found._id, { status: "CANCELLED", updated_at: Date.now() });
                    stats.appointmentsUpdated++;
                }
                continue;
            }
            const insertedId = await ctx.db.insert("appointments", a.doc);
            apptIdMap.set(a.mysql_id, String(insertedId));
            existingApptByKey.set(key, { _id: insertedId, ...a.doc });
            stats.appointmentsInserted++;
        }

        // 2. OPD Queue
        for (const q of args.opdQueue) {
            const existing = await ctx.db
                .query("opd_queue")
                .withIndex("by_queue_id", (idx) => idx.eq("queue_id", q.queue_id))
                .first();
            if (existing) continue;
            const doc = { ...q };
            if (doc.appointmentId && apptIdMap.has(doc.appointmentId)) {
                doc.appointmentId = apptIdMap.get(doc.appointmentId);
            }
            await ctx.db.insert("opd_queue", doc);
            stats.opdInserted++;
        }

        // 3. Prescriptions
        const rxIdMap = new Map<string, string>();
        const existingRxOnDate = await ctx.db
            .query("prescriptions")
            .withIndex("by_date", (idx) => idx.eq("prescription_date", args.date))
            .collect();

        for (const rx of args.prescriptions) {
            const rxMedSig = JSON.stringify(rx.doc.medicines || []);
            const dup = existingRxOnDate.find(
                (r) =>
                    r.reference_number === rx.doc.reference_number &&
                    normalizeNameForIndex(r.patient_name) === normalizeNameForIndex(rx.doc.patient_name) &&
                    normalizePhone10(r.phone_number) === normalizePhone10(rx.doc.phone_number) &&
                    JSON.stringify(r.medicines || []) === rxMedSig
            );
            if (dup) {
                rxIdMap.set(rx.mysql_id, String(dup._id));
                continue;
            }
            const newRxId = await ctx.db.insert("prescriptions", rx.doc);
            rxIdMap.set(rx.mysql_id, String(newRxId));
            existingRxOnDate.push({ _id: newRxId, ...rx.doc } as any);
            stats.rxInserted++;
        }

        // 4. Bills (check existing bill_number collisions across bills table)
        const allBills = await ctx.db.query("bills").collect();
        const usedBillNums = new Set<string>(
            allBills.map((b) => b.bill_number).filter((n): n is string => Boolean(n))
        );
        const existingBillByRx = new Set<string>(allBills.map((b) => b.prescription_id));
        const yearPrefix = `CRX-INV-${args.date.slice(0, 4)}-`;
        let maxBillSeq = allBills.reduce((max, b) => {
            if (typeof b.bill_number === "string" && b.bill_number.startsWith(yearPrefix)) {
                const n = parseInt(b.bill_number.slice(yearPrefix.length), 10);
                if (!isNaN(n) && n > max) return n;
            }
            return max;
        }, 0);

        for (const b of args.bills) {
            const mappedRxId = rxIdMap.get(b.mysql_rx_id) || b.mysql_rx_id;
            if (existingBillByRx.has(mappedRxId)) continue;

            let billNumber = b.doc.bill_number;
            if (!billNumber || usedBillNums.has(billNumber)) {
                maxBillSeq++;
                while (usedBillNums.has(`${yearPrefix}${String(maxBillSeq).padStart(3, "0")}`)) {
                    maxBillSeq++;
                }
                billNumber = `${yearPrefix}${String(maxBillSeq).padStart(3, "0")}`;
            }
            usedBillNums.add(billNumber);
            existingBillByRx.add(mappedRxId);

            await ctx.db.insert("bills", {
                ...b.doc,
                prescription_id: mappedRxId,
                bill_number: billNumber,
                bill_date: b.doc.bill_date || args.date,
            });
            stats.billsInserted++;
        }

        // 5. Medicine sales (multiset match so same-day identical medicine sales for multiple patients are all preserved)
        const existingSales = await ctx.db
            .query("medicine_sales")
            .withIndex("by_sale_date", (q) => q.eq("sale_date", args.date))
            .collect();
        const saleKey = (s: any) =>
            `${s.sale_date}|${(s.medicine_name || "").trim().toLowerCase()}|${s.quantity}|${s.total_amount}|${s.unit_price}`;
        const existingSaleCounts = new Map<string, number>();
        for (const es of existingSales) {
            const k = saleKey(es);
            existingSaleCounts.set(k, (existingSaleCounts.get(k) || 0) + 1);
        }

        const allMeds = await ctx.db.query("medicines").collect();
        const medIdByName = new Map<string, Id<"medicines">>();
        for (const m of allMeds) {
            medIdByName.set(m.name.trim().toLowerCase(), m._id);
        }

        for (const s of args.medicineSales) {
            const k = saleKey(s);
            const remainingExisting = existingSaleCounts.get(k) || 0;
            if (remainingExisting > 0) {
                existingSaleCounts.set(k, remainingExisting - 1);
                continue;
            }
            const resolvedMedId = medIdByName.get((s.medicine_name || "").trim().toLowerCase());
            const mappedRxId = s.prescription_id ? rxIdMap.get(s.prescription_id) || s.prescription_id : undefined;
            await ctx.db.insert("medicine_sales", {
                ...(resolvedMedId ? { medicine_id: resolvedMedId } : {}),
                medicine_name: s.medicine_name,
                ...(s.company ? { company: s.company } : {}),
                quantity: s.quantity,
                unit_price: s.unit_price,
                ...(typeof s.unit_cost === "number" ? { unit_cost: s.unit_cost } : {}),
                total_amount: s.total_amount,
                sale_date: s.sale_date,
                ...(mappedRxId ? { prescription_id: mappedRxId } : {}),
            });
            stats.medSalesInserted++;
        }

        return stats;
    },
});

export const cleanupZeroPhoneRun2Duplicates = mutation({
    args: {},
    handler: async (ctx) => {
        const dupPatientRefs = ["CRX1520", "CRX1521", "CRX1522"];
        let deletedPatients = 0;
        let deletedRx = 0;
        let deletedBills = 0;

        for (const ref of dupPatientRefs) {
            const p = await ctx.db
                .query("patients")
                .withIndex("by_reference", (q) => q.eq("reference_number", ref))
                .first();
            if (p) {
                const sEntry = await ctx.db
                    .query("patient_search")
                    .withIndex("by_patient", (q) => q.eq("patient_id", p._id))
                    .first();
                if (sEntry) await ctx.db.delete(sEntry._id);
                await ctx.db.delete(p._id);
                deletedPatients++;
            }

            const rxRows = await ctx.db
                .query("prescriptions")
                .withIndex("by_reference", (q) => q.eq("reference_number", ref))
                .collect();
            for (const rx of rxRows) {
                const bill = await ctx.db
                    .query("bills")
                    .withIndex("by_prescription", (q) => q.eq("prescription_id", String(rx._id)))
                    .first();
                if (bill) {
                    await ctx.db.delete(bill._id);
                    deletedBills++;
                }
                await ctx.db.delete(rx._id);
                deletedRx++;
            }
        }

        const counter = await ctx.db
            .query("reference_counter")
            .withIndex("by_counter_id", (q) => q.eq("counter_id", 1))
            .first();
        if (counter && counter.current_number > 1519) {
            await ctx.db.patch(counter._id, { current_number: 1519 });
        }

        return { deletedPatients, deletedRx, deletedBills, nextCounter: 1519 };
    },
});

export const stampDec11To12BillDatesAndCatalogs = mutation({
    args: {
        medicines: v.array(v.any()),
        templates: v.array(v.any()),
        diagnoses: v.array(v.any()),
        complaints: v.array(v.any()),
    },
    handler: async (ctx, args) => {
        let billsStamped = 0;
        let medicinesInserted = 0;
        let templatesInserted = 0;
        let diagnosesInserted = 0;
        let complaintsInserted = 0;
        let medSalesLinked = 0;

        // 1. Stamp bill_date on all 2026-12-11 and 2026-12-12 bills
        for (const date of ["2026-12-11", "2026-12-12"]) {
            const rxList = await ctx.db
                .query("prescriptions")
                .withIndex("by_date", (q) => q.eq("prescription_date", date))
                .collect();
            for (const rx of rxList) {
                const bill = await ctx.db
                    .query("bills")
                    .withIndex("by_prescription", (q) => q.eq("prescription_id", String(rx._id)))
                    .first();
                if (bill && (bill as any).bill_date !== date) {
                    await ctx.db.patch(bill._id, { bill_date: date });
                    billsStamped++;
                }
            }
        }

        // 2. Insert missing medicines
        const existingMeds = await ctx.db.query("medicines").collect();
        const medByName = new Map<string, Id<"medicines">>();
        for (const m of existingMeds) {
            medByName.set(m.name.trim().toLowerCase(), m._id);
        }
        for (const m of args.medicines) {
            const key = String(m.name || "").trim().toLowerCase();
            if (!key || medByName.has(key)) continue;
            const id = await ctx.db.insert("medicines", m);
            medByName.set(key, id);
            medicinesInserted++;
        }

        // 3. Backfill medicine_id on 2026-12-11 and 2026-12-12 medicine_sales
        for (const date of ["2026-12-11", "2026-12-12"]) {
            const sales = await ctx.db
                .query("medicine_sales")
                .withIndex("by_sale_date", (q) => q.eq("sale_date", date))
                .collect();
            for (const s of sales) {
                if (s.medicine_id) continue;
                const medId = medByName.get((s.medicine_name || "").trim().toLowerCase());
                if (medId) {
                    await ctx.db.patch(s._id, { medicine_id: medId });
                    medSalesLinked++;
                }
            }
        }

        // 4. Insert missing clinical templates
        for (const tpl of args.templates) {
            const existing = await ctx.db
                .query("clinical_templates")
                .withIndex("by_template_id", (q) => q.eq("template_id", tpl.template_id))
                .first();
            if (existing) continue;
            await ctx.db.insert("clinical_templates", tpl);
            templatesInserted++;
        }

        // 5. Insert missing diagnoses & complaints
        const existingDx = await ctx.db.query("diagnoses").collect();
        const dxNames = new Set(existingDx.map((d) => d.name.trim().toLowerCase()));
        for (const d of args.diagnoses) {
            const key = String(d.name || "").trim().toLowerCase();
            if (!key || dxNames.has(key)) continue;
            await ctx.db.insert("diagnoses", d);
            dxNames.add(key);
            diagnosesInserted++;
        }

        const existingCc = await ctx.db.query("complaints").collect();
        const ccNames = new Set(existingCc.map((c) => c.name.trim().toLowerCase()));
        for (const c of args.complaints) {
            const key = String(c.name || "").trim().toLowerCase();
            if (!key || ccNames.has(key)) continue;
            await ctx.db.insert("complaints", c);
            ccNames.add(key);
            complaintsInserted++;
        }

        return {
            billsStamped,
            medicinesInserted,
            medSalesLinked,
            templatesInserted,
            diagnosesInserted,
            complaintsInserted,
        };
    },
});

export const normalizeDeepaFatingRecords = mutation({
    args: {},
    handler: async (ctx) => {
        const correctPhone = "8390965239";
        const correctName = "Deepa Fating";
        const correctRef = "CRX1376";

        const isDeepa = (name?: string, phone?: string, ref?: string) => {
            const n = (name || "").trim().toLowerCase();
            const p10 = normalizePhone10(phone);
            const r = (ref || "").trim().toUpperCase();
            return (
                r === correctRef ||
                p10 === "8390965239" ||
                p10 === "9390965239" ||
                (n.includes("deepa") && n.includes("fating"))
            );
        };

        const patient = await ctx.db
            .query("patients")
            .withIndex("by_reference", (q) => q.eq("reference_number", correctRef))
            .first();
        if (!patient) throw new Error("CRX1376 patient not found");

        await ctx.db.patch(patient._id, {
            name: correctName,
            name_lower: normalizeNameForIndex(correctName),
            phone_number: correctPhone,
            identity_hash: computeIdentityHash(correctPhone, correctName),
            last_visit_date: "2026-12-15",
            previous_visit_date: "2026-12-11",
            visit_dates_initialized: true,
        });
        await syncPatientSearch(ctx, patient._id, buildSearchTerms(correctName, correctPhone, correctRef));

        let rxUpdated = 0;
        const rxByRef = await ctx.db
            .query("prescriptions")
            .withIndex("by_reference", (q) => q.eq("reference_number", correctRef))
            .collect();
        const rxByOldPhone = await ctx.db
            .query("prescriptions")
            .withIndex("by_phone", (q) => q.eq("phone_number", "9390965239"))
            .collect();
        const seenRx = new Set<string>();
        for (const rx of [...rxByRef, ...rxByOldPhone]) {
            const id = String(rx._id);
            if (seenRx.has(id)) continue;
            seenRx.add(id);
            if (!isDeepa(rx.patient_name, rx.phone_number, rx.reference_number)) continue;
            await ctx.db.patch(rx._id, {
                patient_name: correctName,
                phone_number: correctPhone,
                reference_number: correctRef,
            });
            rxUpdated++;
        }

        let opdUpdated = 0;
        for (const date of ["2026-12-11", "2026-12-15"]) {
            const startMs = new Date(`${date}T00:00:00+05:30`).getTime();
            const qRows = await ctx.db
                .query("opd_queue")
                .withIndex("by_registered_at", (q) =>
                    q.gte("registeredAt", new Date(startMs).toISOString()).lt("registeredAt", new Date(startMs + 86400000).toISOString())
                )
                .collect();
            for (const row of qRows) {
                if (!isDeepa(row.name, row.phone, row.uhid)) continue;
                await ctx.db.patch(row._id, {
                    name: correctName,
                    phone: correctPhone,
                    uhid: correctRef,
                    patientId: String(patient._id),
                });
                opdUpdated++;
            }

            const aRows = await ctx.db
                .query("appointments")
                .withIndex("by_date", (q) => q.eq("date", date))
                .collect();
            for (const a of aRows) {
                if (!isDeepa(a.name || a.full_name, a.phone)) continue;
                await ctx.db.patch(a._id, {
                    name: correctName,
                    phone: correctPhone,
                });
            }
        }

        return { patientId: String(patient._id), phone: correctPhone, rxUpdated, opdUpdated };
    },
});
