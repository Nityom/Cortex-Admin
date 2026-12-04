export type ProcedureCategory =
  | 'Registration'
  | 'Consultation'
  | 'Investigation'
  | 'Procedure'
  | 'Bed'
  | 'Nursing'
  | 'OT'
  | 'Surgeon'
  | 'Other'
  | 'Medicine';

export interface OpdProcedureSeed {
  name: string;
  category: ProcedureCategory;
  price: number;
}

export const DEFAULT_OPD_PROCEDURES: OpdProcedureSeed[] = [
  { name: 'Consultation Fee (Dr. Vipeen Raut)', category: 'Consultation', price: 400 },
  { name: 'Follow-up Consultation (Dr. Vipeen Raut)', category: 'Consultation', price: 200 },
  { name: 'Consultation Fee (Dr. Shillpa Raut)', category: 'Consultation', price: 200 },
  { name: 'Follow-up Consultation (Dr. Shillpa Raut)', category: 'Consultation', price: 100 },
  { name: 'Registration Fee', category: 'Registration', price: 100 },
  { name: 'Blood Test (CBC / Routine)', category: 'Investigation', price: 300 },
  { name: 'X-Ray / Digital Radiography', category: 'Investigation', price: 300 },
  { name: 'Dressing / Minor Wound Care', category: 'Procedure', price: 500 },
  { name: 'Injection / Nursing Charge', category: 'Procedure', price: 150 },
  { name: 'Physiotherapy Session', category: 'Procedure', price: 500 },
  { name: 'POP Slab / Cast Application', category: 'Procedure', price: 1200 },
  { name: 'Joint Aspiration / Injection', category: 'Procedure', price: 800 },
  { name: 'USG / Ultrasound Scan', category: 'Procedure', price: 700 },
  { name: 'Suturing / Minor Procedure', category: 'Procedure', price: 600 },
  { name: 'Stitch Removal & Dressing', category: 'Procedure', price: 250 },
  { name: 'ECG / Cardiac Trace', category: 'Investigation', price: 250 },
  { name: 'Nebulization Session', category: 'Procedure', price: 150 },
];

/** Non-consultation charges seeded into clinical procedure auto-suggest (consultation has its own toggle). */
export const DEFAULT_CLINICAL_PROCEDURES: { id: number; name: string; price: number }[] =
  DEFAULT_OPD_PROCEDURES
    .filter((p) => p.category !== 'Consultation')
    .map((p, index) => ({
      id: index + 1,
      name: p.name,
      price: p.price,
    }));
