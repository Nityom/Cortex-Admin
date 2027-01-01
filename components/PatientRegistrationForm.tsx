'use client';

import React, { useEffect, useId, useRef, useState } from 'react';
import { useMutation, useQuery } from "@/lib/backend/react";
import { api } from "@/lib/backend/api";
import { hospitalConfig } from '@/config/hospital';
import { isShillpaDoctor, isVipeenDoctor } from '@/lib/doctorColors';
import { getOrCreatePatient, updatePatient } from '@/services/patients';
import { clearPrescriptionCache } from '@/services/prescription';
import type { Patient } from '@/types/patient';
import PatientSearchInput from '@/components/PatientSearchInput';

export type RegistrationValues = { name: string; phone: string; age: string; sex: 'Male' | 'Female' | 'Other'; address: string; doctor: string };

const isGynaeDoctor = (d?: { id: string; specialty: string }) => d?.id === 'dr-shillpa-raut' || d?.specialty === 'gynecology';

const resolveDoctorName = (rawDoctor?: string) => {
  if (!rawDoctor) return null;
  const clean = rawDoctor.trim().toLowerCase();
  const exact = hospitalConfig.doctors.find(d => d.name.toLowerCase() === clean);
  if (exact) return exact.name;
  if (isShillpaDoctor(rawDoctor)) return hospitalConfig.doctors.find(isGynaeDoctor)?.name || null;
  if (isVipeenDoctor(rawDoctor)) return hospitalConfig.doctors.find(d => !isGynaeDoctor(d))?.name || null;
  return null;
};

export default function PatientRegistrationForm({ mode, patients, initialPatient, initialDoctor, onCancel, onWalkIn, onBooked }: {
  mode: 'walkin' | 'appointment'; patients: Patient[]; initialPatient?: Patient | null; initialDoctor?: string;
  onCancel: () => void; onWalkIn?: (values: RegistrationValues, patient: Patient | null) => Promise<void>; onBooked?: () => void;
}) {
  const firstDoctor = initialDoctor && initialDoctor !== 'All' ? initialDoctor : hospitalConfig.doctors[0].name;
  const defaultSex = (doctor: string) => isGynaeDoctor(hospitalConfig.doctors.find(d => d.name === doctor)) ? 'Female' : 'Male';
  const [values, setValues] = useState<RegistrationValues>({ name: initialPatient?.name || '', phone: initialPatient?.phone_number || '', age: initialPatient?.age != null ? String(initialPatient.age) : '', sex: (initialPatient?.sex as RegistrationValues['sex']) || defaultSex(firstDoctor), address: initialPatient?.address || '', doctor: firstDoctor });
  const [patient, setPatient] = useState<Patient | null>(initialPatient || null);
  const [manualGender, setManualGender] = useState(false);
  const manualDoctorRef = useRef(false);
  const appliedDoctorKeyRef = useRef('');
  const [date, setDate] = useState('');
  const [time, setTime] = useState('');
  const [notes, setNotes] = useState('');
  const [busy, setBusy] = useState(false);
  const lock = useRef(false);
  const doctorGroupName = useId();
  const [error, setError] = useState('');
  const createAppointment = useMutation(api.appointments.create);
  const upsertOpdQueue = useMutation(api.opd_queue.upsert);
  const bookedSlots = useQuery(api.appointments.getBookedSlots, mode === 'appointment' && date && values.doctor ? { date, doctor_name: values.doctor } : 'skip');
  const todayStr = (() => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  })();
  const liveTodayQueue = useQuery(api.opd_queue.list, mode === 'appointment' && date === todayStr ? { date: todayStr } : 'skip');
  const patientLookupKey = patient ? String(patient.id || patient.reference_number || patient.phone_number || patient.name) : '';
  const lastVisits = useQuery(
    api.prescriptions.getLastVisitsForPatients,
    patientLookupKey && (patient?.reference_number || patient?.phone_number)
      ? { items: [{ key: patientLookupKey, uhid: patient.reference_number || undefined, phone: patient.phone_number || undefined }] }
      : 'skip'
  );
  useEffect(() => {
    if (!patientLookupKey || !lastVisits || manualDoctorRef.current) return;
    if (appliedDoctorKeyRef.current === patientLookupKey) return;
    const visitDoctor = lastVisits[patientLookupKey]?.doctor;
    const resolved = resolveDoctorName(visitDoctor);
    appliedDoctorKeyRef.current = patientLookupKey;
    if (resolved) {
      setValues(v => (v.doctor === resolved ? v : { ...v, doctor: resolved }));
    }
  }, [patientLookupKey, lastVisits]);
  const selectPatient = (p: Patient) => {
    manualDoctorRef.current = false;
    appliedDoctorKeyRef.current = '';
    setPatient(p);
    setValues(v => ({ ...v, name: p.name, phone: p.phone_number, age: String(p.age ?? ''), sex: p.sex as RegistrationValues['sex'], address: p.address || '' }));
  };
  const isGynaeSelected = isGynaeDoctor(hospitalConfig.doctors.find(d => d.name === values.doctor));
  const input = 'mt-1.5 h-14 w-full rounded-xl border border-slate-300 bg-white px-4 text-base text-slate-900 outline-none focus:border-emerald-700 focus:ring-2 focus:ring-emerald-100 max-[1100px]:h-11 [@media(max-height:800px)]:h-10';
  const submit = async (e: React.FormEvent) => {
    e.preventDefault(); if (lock.current) return; setError('');
    if (!values.name.trim() || !/^\d{10}$/.test(values.phone) || values.age === '' || Number(values.age) < 0 || !values.doctor) { setError('Enter a name, 10-digit mobile number, valid age and doctor.'); return; }
    if (mode === 'appointment' && (!date || !time)) { setError('Choose an appointment date and time.'); return; }
    if (mode === 'appointment' && (!bookedSlots || bookedSlots.includes(time))) { setError(bookedSlots ? 'This time is already booked for the selected doctor.' : 'Checking availability. Please try again.'); return; }
    lock.current = true; setBusy(true);
    try {
      if (mode === 'walkin') await onWalkIn?.(values, patient);
      else {
        const trimmedName = values.name.trim();
        const trimmedAddress = values.address.trim() || undefined;
        let saved: Patient;
        if (patient?.id && !String(patient.id).startsWith('TMP-')) {
          const nextAgeNum = Number(values.age);
          const needsUpdate =
            trimmedName !== patient.name ||
            values.phone !== patient.phone_number ||
            (!Number.isNaN(nextAgeNum) && nextAgeNum !== Number(patient.age)) ||
            values.sex !== patient.sex ||
            (trimmedAddress && trimmedAddress !== (patient.address || ''));
          if (needsUpdate) {
            saved = await updatePatient(String(patient.id), {
              name: trimmedName,
              phone_number: values.phone,
              age: !Number.isNaN(nextAgeNum) ? nextAgeNum : patient.age,
              sex: values.sex,
              address: trimmedAddress ?? patient.address,
            });
            clearPrescriptionCache();
          } else {
            saved = patient;
          }
        } else {
          saved = await getOrCreatePatient({ name: trimmedName, phone_number: values.phone, age: Number(values.age), sex: values.sex, address: trimmedAddress });
        }

        const newApptId = await createAppointment({
          name: saved.name,
          phone: saved.phone_number,
          age: String(saved.age),
          address: saved.address || trimmedAddress,
          doctor_name: values.doctor,
          date,
          time,
          notes: notes.trim() || undefined,
          status: 'CONFIRMED',
          is_offline: true,
        });

        // If booked for Today, immediately add to OPD Queue so the patient appears in Waiting right away.
        if (date === todayStr && newApptId) {
          try {
            const dept = isShillpaDoctor(values.doctor)
              ? 'Obstetrics & Gynaecology'
              : 'Orthopaedics & Joint Replacement';
            const targetDocKey = values.doctor.toLowerCase().replace(/l+/g, 'l');
            const queueList = Array.isArray(liveTodayQueue) ? liveTodayQueue : [];
            const docTokens = queueList
              .filter((q: any) => {
                const qDoc = (q.doctor || '').toLowerCase().replace(/l+/g, 'l');
                return qDoc.includes(targetDocKey) || targetDocKey.includes(qDoc);
              })
              .map((q: any) => parseInt(q.token, 10))
              .filter((n: number) => !isNaN(n) && n > 0);
            const nextToken = docTokens.length > 0 ? Math.max(...docTokens) + 1 : 1;
            const tokenStr = String(nextToken).padStart(2, '0');
            const registeredAtIso = new Date(`${date}T${time || '09:00'}:00+05:30`).toISOString();
            await upsertOpdQueue({
              id: `opd_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
              token: tokenStr,
              uhid: (saved.reference_number || '').replace(/^CH/i, 'CRX'),
              patientId: saved.id,
              appointmentId: String(newApptId),
              name: saved.name,
              age: String(saved.age ?? values.age),
              ageUnit: 'years',
              sex: (saved.sex as any) || values.sex,
              phone: saved.phone_number,
              address: saved.address || trimmedAddress || '',
              doctor: values.doctor,
              department: dept,
              priority: 'Normal',
              visitType: patient ? 'Routine Follow-up' : 'Appointment',
              status: 'Waiting',
              vitals: {},
              consultationFee: 0,
              paymentMode: 'Free / Exempt',
              registeredAt: registeredAtIso,
              time,
            });
            if (typeof window !== 'undefined') {
              window.dispatchEvent(new Event('cortex_queue_updated'));
            }
          } catch (qErr) {
            console.warn('Could not auto-add today appointment to OPD queue:', qErr);
          }
        }
        onBooked?.();
      }
    } catch (e: any) { setError(e?.message || 'Unable to save. Please try again.'); } finally { lock.current = false; setBusy(false); }
  };
  return <form onSubmit={submit} className="flex min-h-[650px] flex-col rounded-2xl border border-slate-200 bg-white p-8 shadow-sm max-[1100px]:min-h-0 max-[1100px]:p-6 [@media(max-height:800px)]:min-h-0 [@media(max-height:800px)]:p-4 max-[800px]:p-4">
    <div className="grid gap-7 max-[1100px]:gap-4 [@media(max-height:800px)]:gap-3">
      {patient && (
        <div className="flex items-center justify-between rounded-xl border border-emerald-200 bg-emerald-50/70 px-3.5 py-2 text-xs text-emerald-900">
          <span>
            Linked existing patient: <strong>{patient.name}</strong>{patient.reference_number ? ` (${patient.reference_number})` : ''} — edits update existing records without creating a new ID.
          </span>
          <button type="button" onClick={() => setPatient(null)} className="font-semibold text-emerald-700 underline hover:text-emerald-900">
            New patient instead
          </button>
        </div>
      )}
      <div className="grid gap-5 sm:grid-cols-2"><label className="text-sm font-semibold text-slate-700">Full Name <span className="text-red-600">*</span><PatientSearchInput value={values.name} searchType="name" required patients={patients} onChange={name => setValues(v => ({ ...v, name }))} onSelectPatient={selectPatient} inputClassName={`${input} !pl-10 !pr-9`} /></label><label className="text-sm font-semibold text-slate-700">Mobile Number <span className="text-red-600">*</span><PatientSearchInput value={values.phone} searchType="phone" required patients={patients} onChange={phone => setValues(v => ({ ...v, phone: phone.replace(/\D/g, '').slice(0, 10) }))} onSelectPatient={selectPatient} inputClassName={`${input} !pl-10 !pr-9`} /></label></div>
      <div className="grid gap-5 sm:grid-cols-2"><label className="text-sm font-semibold text-slate-700">Age <span className="text-red-600">*</span><input className={input} type="number" min="0" max="150" required value={values.age} onChange={e => setValues({ ...values, age: e.target.value })}/></label><label className="text-sm font-semibold text-slate-700">Gender <span className="text-red-600">*</span><select className={input} value={values.sex} onChange={e => { setManualGender(true); setValues({ ...values, sex: e.target.value as RegistrationValues['sex'] }); }}><option>Male</option><option>Female</option><option>Other</option></select></label></div>
      <label className="text-sm font-semibold text-slate-700">Address / City<textarea className={`${input} h-[90px] resize-y py-3 max-[1100px]:h-16 [@media(max-height:800px)]:h-14`} value={values.address} onChange={e => setValues({ ...values, address: e.target.value })}/></label>
      <fieldset className="m-0 border-0 p-0">
        <legend className="mb-1.5 text-sm font-semibold text-slate-700">Consulting Doctor <span aria-hidden="true" className="text-red-600">*</span></legend>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          {hospitalConfig.doctors.map(d => {
            const isSelected = values.doctor === d.name;
            const isPink = isGynaeDoctor(d);
            const subtitle = d.designation || d.subSpecialty || d.specialty;
            return (
              <label
                key={d.id}
                className={`relative flex cursor-pointer items-center justify-between gap-3 rounded-xl border-2 p-3.5 text-left transition-colors focus-within:outline-2 focus-within:outline-offset-2 ${
                  isSelected
                    ? isPink
                      ? 'border-[#f472b6] bg-[#fdf2f8] text-[#500724] shadow-sm focus-within:outline-[#be185d]'
                      : 'border-[#62ad83] bg-[#eff7f1] text-[#12372c] shadow-sm focus-within:outline-[#176e56]'
                    : 'border-[#e2e8f0] bg-[#f8fafc] text-[#334155] hover:bg-[#f1f5f9] focus-within:outline-[#176e56]'
                }`}
              >
                <input
                  type="radio"
                  name={doctorGroupName}
                  value={d.name}
                  checked={isSelected}
                  required
                  onChange={() => {
                    manualDoctorRef.current = true;
                    const doctor = d.name;
                    setValues(v => ({
                      ...v,
                      doctor,
                      sex: !patient && !manualGender && isPink ? 'Female' : v.sex,
                    }));
                  }}
                  className="sr-only"
                />
                <div className="min-w-0">
                  <div className="flex items-center gap-2 text-sm font-bold">
                    <span
                      aria-hidden="true"
                      className={`h-2.5 w-2.5 shrink-0 rounded-full ${
                        isSelected ? (isPink ? 'bg-[#db2777]' : 'bg-[#247e5d]') : 'bg-[#94a3b8]'
                      }`}
                    />
                    <span className="truncate">{d.name}</span>
                  </div>
                  <p className="mt-0.5 text-xs opacity-80">{subtitle}</p>
                </div>
                {isSelected && (
                  <span aria-hidden="true" className={`shrink-0 text-sm font-bold ${isPink ? 'text-[#be185d]' : 'text-[#176e56]'}`}>
                    ✓
                  </span>
                )}
              </label>
            );
          })}
        </div>
      </fieldset>
      {mode === 'appointment' && <><div className="grid gap-5 sm:grid-cols-2"><label className="text-sm font-semibold text-slate-700">Appointment Date <span className="text-red-600">*</span><input className={input} type="date" required value={date} onChange={e => setDate(e.target.value)}/></label><label className="text-sm font-semibold text-slate-700">Appointment Time <span className="text-red-600">*</span><input className={input} type="time" required value={time} onChange={e => setTime(e.target.value)}/>{time && bookedSlots?.includes(time) && <span className="mt-1 block text-sm text-red-700">This time is already booked.</span>}</label></div><label className="text-sm font-semibold text-slate-700">Reason / Notes <span className="font-normal text-slate-500">(optional)</span><input className={input} value={notes} onChange={e => setNotes(e.target.value)}/></label></>}
    </div>
    {error && <p role="alert" className="mt-4 text-sm text-red-700">{error}</p>}
    <div className="mt-auto flex flex-wrap justify-end gap-3 pt-8 max-[1100px]:pt-4 [@media(max-height:800px)]:pt-4"><button type="button" onClick={onCancel} disabled={busy} className="h-12 cursor-pointer rounded-xl border border-[#cbd5e1] bg-[#ffffff] px-5 text-sm font-semibold text-[#334155] hover:bg-[#f8fafc]">Cancel</button><button type="submit" disabled={busy} className={`h-12 cursor-pointer rounded-xl px-6 text-sm font-semibold text-[#ffffff] disabled:opacity-50 ${isGynaeSelected ? "bg-[#be185d] hover:bg-[#9d174d]" : "bg-[#176e56] hover:bg-[#155944]"}`}>{busy ? 'Saving…' : mode === 'walkin' ? 'Generate Token & Add to Queue' : 'Confirm Appointment'}</button></div>
  </form>;
}
