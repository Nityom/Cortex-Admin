/**
 * Svaasth-HMS White-Label Hospital Configuration
 * 
 * To brand this application for any hospital or clinic:
 * Simply update this configuration file. All letterheads, billing receipts,
 * PDF prescriptions, logos, contacts, fee schedules, and active module
 * toggles will adapt automatically.
 */

export interface DoctorProfile {
  id: string;
  name: string;
  degrees: string;
  registrationNumber: string;
  fellowshipOrDiplomate?: string;
  designation: string;
  subSpecialty?: string;
  specialty: 'orthopaedic' | 'gynecology' | 'dental' | 'general' | 'pediatric' | 'other';
  email: string;
  signatureUrl: string;
  consultationFee: {
    firstVisit: number;
    followupVisit: number;
    followupValidityDays: number;
  };
}

export interface HospitalConfig {
  id: string;
  name: string;
  legalName: string;
  tagline: string;
  address: {
    line1: string;
    line2: string;
    city: string;
    state: string;
    pincode: string;
    fullFormatted: string;
  };
  contacts: {
    phones: string[];
    mobile: string;
    landline?: string;
    whatsapp: string;
    email: string;
    website?: string;
  };
  schedule: {
    opdTimings: string;
    clinicDetails?: string;
    sundayStatus?: string;
  };
  branding: {
    primaryColor: string;       // Primary brand accent (e.g. #7B1828)
    primaryHover: string;
    accentTeal: string;         // Svaasth EMR brand secondary
    logoUrl: string;            // Main hospital logo (sidebar, letterhead)
    emailLogoUrl: string;       // Lightweight compressed logo for email HTML
    faviconUrl: string;
    svasthLogoUrl: string;      // Svaasth-HMS master engine badge
    poweredBySvasth: boolean;   // Toggle "Powered by Svaasth-HMS" footer/badge
  };
  doctors: DoctorProfile[];
  modules: {
    appointments: boolean;
    patientManagement: boolean;
    opd: boolean;
    ipd: boolean;
    billing: boolean;
    prescription: boolean;
    clinicalTemplates: boolean;
    medicinesCatalog: boolean;
    inventory: boolean;
    salesReport: boolean;
    installments: boolean;
    specialties: {
      orthopaedics: boolean;
      obstetricsGynaecology: boolean;
      dental: boolean;
    };
  };
}

export const hospitalConfig: HospitalConfig = {
  id: "cortex-hospital",
  name: "Cortex Hospital",
  legalName: "Cortex Hospital",
  tagline: "Hospital",
  address: {
    line1: "Aarti Chowk",
    line2: "Nagpur Road",
    city: "Wardha",
    state: "Maharashtra",
    pincode: "442001",
    fullFormatted: "Cortex Hospital, Aarti Chowk, Nagpur Road, Wardha - 442001",
  },
  contacts: {
    phones: ["07152-255795", "9373280505"],
    mobile: "9373280505",
    landline: "07152-255795",
    whatsapp: "919373280505",
    email: "cortexhospital@gmail.com",
    website: "https://cortexhospital.com",
  },
  schedule: {
    opdTimings: "Mon. to Fri. - 10 am to 1 pm & 6 pm to 8 pm | Sat. - 10 am to 1 pm | Sunday Closed",
    clinicDetails: "HIP & KNEE JOINT CLINIC • Every Thursday 6 pm to 8 pm",
    sundayStatus: "Sunday OPD Closed",
  },
  branding: {
    primaryColor: "#7B1828", // Cortex Maroon
    primaryHover: "#5e121e",
    accentTeal: "#0d9488",  // Svaasth Teal
    logoUrl: "/cortex_logo.png",
    emailLogoUrl: "/cortex_logo_email.png",
    faviconUrl: "/Svaasth_favicon.png",
    svasthLogoUrl: "/Svaasth_logo.png",
    poweredBySvasth: true,
  },
  doctors: [
    {
      id: "dr-vipeen-raut",
      name: "Dr. Vipeen Raut",
      degrees: "M.B.B.S., Dip.Ortho., DNB Ortho",
      registrationNumber: "1692/03/2002",
      fellowshipOrDiplomate: "Diplomate of National Board (Orthopaedics)",
      designation: "Consulting Orthopaedic and Joint Replacement Surgeon",
      specialty: "orthopaedic",
      email: "drvipeenraut@cortexhospital.com",
      signatureUrl: "/sign.png",
      consultationFee: {
        firstVisit: 400,
        followupVisit: 300,
        followupValidityDays: 30,
      },
    },
    {
      id: "dr-shillpa-raut",
      name: "Dr. Shillpa Raut",
      degrees: "M.B.B.S., M.D. (Gynecology & Obstetrics)",
      registrationNumber: "2004/05/1842",
      designation: "Consulting Gynecologist & Obstetrician",
      subSpecialty: "Maternity, Infertility & Women Care Specialist",
      specialty: "gynecology",
      email: "drshillparaut@cortexhospital.com",
      signatureUrl: "/sign1.png",
      consultationFee: {
        firstVisit: 200,
        followupVisit: 100,
        followupValidityDays: 10,
      },
    },
  ],
  modules: {
    appointments: true,
    patientManagement: true,
    opd: true,
    ipd: true,
    billing: true,
    prescription: true,
    clinicalTemplates: true,
    medicinesCatalog: true,
    inventory: true,
    salesReport: true,
    installments: true,
    specialties: {
      orthopaedics: true,
      obstetricsGynaecology: true,
      dental: false,
    },
  },
};

/** Helper to find doctor profile by name matching */
export function getDoctorProfile(doctorName?: string): DoctorProfile | undefined {
  if (!doctorName) return hospitalConfig.doctors[0];
  const clean = doctorName.toLowerCase().trim();
  return (
    hospitalConfig.doctors.find((doc) => clean.includes(doc.name.toLowerCase()) || doc.name.toLowerCase().includes(clean)) ||
    hospitalConfig.doctors[0]
  );
}

export interface DoctorLeavePeriod {
  start_date: string; // YYYY-MM-DD (inclusive)
  end_date: string;   // YYYY-MM-DD (inclusive)
  reason?: string;
}

export interface LiveDoctorFeeRecord {
  name: string;
  first_visit_fee?: number;
  followup_fee?: number;
  followup_validity_days?: number;
  leave_periods?: DoctorLeavePeriod[];
}

function matchLiveDoctorRecord(
  doctorName?: string,
  liveDoctors?: LiveDoctorFeeRecord[]
): LiveDoctorFeeRecord | undefined {
  if (!liveDoctors || liveDoctors.length === 0) return undefined;
  const doc = getDoctorProfile(doctorName);
  const targetName = (doctorName || doc?.name || '').toLowerCase().trim();
  if (!targetName) return undefined;
  return liveDoctors.find((d) => {
    const candidate = (d.name || '').toLowerCase().trim();
    return candidate === targetName || candidate.includes(targetName) || targetName.includes(candidate);
  });
}

/** Resolve live fee settings from Convex doctors list, falling back to hospitalConfig defaults */
export function resolveDoctorFeeConfig(
  doctorName?: string,
  liveDoctors?: LiveDoctorFeeRecord[]
): { firstVisit: number; followupVisit: number; followupValidityDays: number } {
  const doc = getDoctorProfile(doctorName);
  const fallback = doc?.consultationFee ?? {
    firstVisit: 400,
    followupVisit: 300,
    followupValidityDays: 30,
  };

  const matched = matchLiveDoctorRecord(doctorName, liveDoctors);
  if (!matched) return fallback;

  return {
    firstVisit: matched.first_visit_fee ?? fallback.firstVisit,
    followupVisit: matched.followup_fee ?? fallback.followupVisit,
    followupValidityDays: matched.followup_validity_days ?? fallback.followupValidityDays,
  };
}

/** Returns all scheduled leave periods for a doctor, optionally filtering out past leaves before minEndDate (YYYY-MM-DD). */
export function getDoctorLeavePeriods(
  doctorName?: string,
  liveDoctors?: LiveDoctorFeeRecord[],
  minEndDate?: string
): DoctorLeavePeriod[] {
  const matched = matchLiveDoctorRecord(doctorName, liveDoctors);
  const raw = Array.isArray(matched?.leave_periods) ? matched.leave_periods : [];
  return raw
    .filter((p) => p && /^\d{4}-\d{2}-\d{2}$/.test(p.start_date) && /^\d{4}-\d{2}-\d{2}$/.test(p.end_date))
    .filter((p) => !minEndDate || p.end_date >= minEndDate)
    .sort((a, b) => a.start_date.localeCompare(b.start_date) || a.end_date.localeCompare(b.end_date));
}

/** Returns the matching leave period if dateStr (YYYY-MM-DD) falls inside any leave period for the doctor. */
export function getDoctorLeaveForDate(
  doctorName?: string,
  dateStr?: string,
  liveDoctors?: LiveDoctorFeeRecord[]
): DoctorLeavePeriod | null {
  if (!dateStr || !/^\d{4}-\d{2}-\d{2}$/.test(dateStr)) return null;
  const periods = getDoctorLeavePeriods(doctorName, liveDoctors);
  return periods.find((p) => dateStr >= p.start_date && dateStr <= p.end_date) || null;
}

/** Format YYYY-MM-DD as concise human readable date (e.g. 30 Dec 2026). */
export function formatLeaveDateLabel(dateStr: string): string {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(dateStr)) return dateStr;
  const [y, m, d] = dateStr.split('-').map(Number);
  const dt = new Date(y, m - 1, d);
  return dt.toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
}

export function formatLeaveRangeLabel(leave: DoctorLeavePeriod): string {
  if (leave.start_date === leave.end_date) {
    return formatLeaveDateLabel(leave.start_date);
  }
  return `${formatLeaveDateLabel(leave.start_date)} – ${formatLeaveDateLabel(leave.end_date)}`;
}

/** Helper to calculate consultation charge based on previous visits within validity days */
export function calculateDoctorConsultationFee(
  doctorName?: string,
  isFollowupWithinValidity: boolean = false,
  liveDoctors?: LiveDoctorFeeRecord[]
): number {
  const fees = resolveDoctorFeeConfig(doctorName, liveDoctors);
  return isFollowupWithinValidity ? fees.followupVisit : fees.firstVisit;
}

