import { v } from "convex/values";
import { internalAction, internalQuery } from "./_generated/server";
import { internal } from "./_generated/api";

export function isExternalAppointment(appt: {
  notes?: string;
  is_offline?: boolean;
}): boolean {
  const notes = (appt.notes ?? "").toLowerCase();
  return (
    notes.includes("whatsapp") ||
    notes.includes("website") ||
    appt.is_offline === false
  );
}

export function isExternalQueueId(queueId?: string | null): boolean {
  if (!queueId) return false;
  return queueId.startsWith("opd_wa_") || queueId.startsWith("appointment_");
}

function normalizePhone10(phone?: string): string {
  const digits = (phone ?? "").replace(/\D/g, "");
  return digits.length >= 10 ? digits.slice(-10) : digits;
}

async function findPatientHint(
  ctx: any,
  opts: { patientId?: string; uhid?: string; phone?: string; name?: string }
) {
  if (opts.patientId) {
    try {
      const byId = await ctx.db.get(opts.patientId as any);
      if (byId) return byId;
    } catch {}
  }

  if (opts.uhid) {
    const norm = opts.uhid.trim().toUpperCase();
    const candidates = norm.startsWith("CH")
      ? [norm, `CRX${norm.slice(2)}`]
      : norm.startsWith("CRX")
        ? [norm, `CH${norm.slice(3)}`]
        : [norm];
    for (const ref of candidates) {
      const found = await ctx.db
        .query("patients")
        .withIndex("by_reference", (q: any) => q.eq("reference_number", ref))
        .first();
      if (found) return found;
    }
  }

  if (opts.phone) {
    const p10 = normalizePhone10(opts.phone);
    const matches = await ctx.db
      .query("patients")
      .withIndex("by_phone", (q: any) => q.eq("phone_number", opts.phone))
      .collect();
    if (matches.length === 1) return matches[0];
    if (matches.length > 1 && opts.name) {
      const targetName = opts.name.trim().toLowerCase();
      const exact = matches.find(
        (m: any) => (m.name ?? "").trim().toLowerCase() === targetName
      );
      if (exact) return exact;
    }
    if (p10 && p10 !== opts.phone) {
      const p10Matches = await ctx.db
        .query("patients")
        .withIndex("by_phone", (q: any) => q.eq("phone_number", p10))
        .collect();
      if (p10Matches.length === 1) return p10Matches[0];
    }
  }

  return null;
}

export const getAppointmentPayload = internalQuery({
  args: { id: v.id("appointments") },
  handler: async (ctx, args) => {
    const appt = await ctx.db.get(args.id);
    if (!appt) return null;

    const uhidMatch = (appt.notes ?? "").match(/UHID:\s*([A-Z0-9-]+)/i);
    const patient = await findPatientHint(ctx, {
      uhid: uhidMatch ? uhidMatch[1] : undefined,
      phone: appt.phone,
      name: appt.name,
    });

    return { appointment: appt, patient };
  },
});

export const getOpdQueuePayload = internalQuery({
  args: { id: v.id("opd_queue") },
  handler: async (ctx, args) => {
    const row = await ctx.db.get(args.id);
    if (!row) return null;

    const patient = await findPatientHint(ctx, {
      patientId: row.patientId,
      uhid: row.uhid,
      phone: row.phone,
      name: row.name,
    });

    return { opd_queue: row, patient };
  },
});

export const pushEvent = internalAction({
  args: {
    type: v.union(v.literal("appointment"), v.literal("opd_queue")),
    action: v.union(v.literal("upsert"), v.literal("remove")),
    id: v.optional(v.string()),
    queue_id: v.optional(v.string()),
  },
  handler: async (ctx, args) => {
    const webhookUrl = process.env.HOSTINGER_WEBHOOK_URL?.trim();
    const syncSecret = process.env.HOSTINGER_SYNC_SECRET?.trim();
    if (!webhookUrl || !syncSecret) {
      return { skipped: true, reason: "missing_webhook_config" };
    }

    let body: Record<string, unknown> = {
      type: args.type,
      action: args.action,
    };

    if (args.type === "appointment") {
      if (args.action === "remove") {
        if (!args.id) return { skipped: true, reason: "missing_id" };
        body.id = args.id;
      } else {
        if (!args.id) return { skipped: true, reason: "missing_id" };
        const data = await ctx.runQuery(
          internal.hostingerSync.getAppointmentPayload,
          { id: args.id as any }
        );
        if (!data) return { skipped: true, reason: "not_found" };
        body.appointment = data.appointment;
        if (data.patient) body.patient = data.patient;
      }
    } else {
      if (args.action === "remove") {
        if (!args.queue_id) return { skipped: true, reason: "missing_queue_id" };
        body.queue_id = args.queue_id;
      } else {
        if (!args.id) return { skipped: true, reason: "missing_id" };
        const data = await ctx.runQuery(
          internal.hostingerSync.getOpdQueuePayload,
          { id: args.id as any }
        );
        if (!data) return { skipped: true, reason: "not_found" };
        body.opd_queue = data.opd_queue;
        if (data.patient) body.patient = data.patient;
      }
    }

    const res = await fetch(webhookUrl, {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        "X-Sync-Secret": syncSecret,
      },
      body: JSON.stringify(body),
    });

    if (!res.ok) {
      const errText = await res.text().catch(() => "");
      throw new Error(
        `Hostinger webhook HTTP ${res.status}: ${errText.slice(0, 300)}`
      );
    }

    return await res.json();
  },
});
