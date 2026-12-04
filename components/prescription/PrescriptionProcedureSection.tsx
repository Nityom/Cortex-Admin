'use client';

import React, { useState } from 'react';
import { Trash2 } from 'lucide-react';

export interface TreatmentItem {
  id: number;
  description: string;
  quantity: number;
  unitPrice: number;
  total: number;
  date?: string;
}

export interface ProcedureOption {
  id: string | number;
  name: string;
  price: number;
}

interface PrescriptionProcedureSectionProps {
  dentalProcedures: ProcedureOption[];
  treatmentItems: TreatmentItem[];
  setTreatmentItems: React.Dispatch<React.SetStateAction<TreatmentItem[]>>;
  applyConsultationCharge: boolean;
  setApplyConsultationCharge: (val: boolean) => void;
  consultationCharge: number;
  setConsultationCharge: (val: number) => void;
  isNewPatient: boolean;
  setRepeatPatient?: (isRepeat: boolean) => void;
  saveProcedureToCatalog: (name: string, price: number) => void;
  defaultDate?: string;
}

export default function PrescriptionProcedureSection({
  dentalProcedures,
  treatmentItems,
  setTreatmentItems,
  applyConsultationCharge,
  setApplyConsultationCharge,
  consultationCharge,
  setConsultationCharge,
  isNewPatient,
  setRepeatPatient,
  saveProcedureToCatalog,
  defaultDate = new Date().toISOString().slice(0, 10),
}: PrescriptionProcedureSectionProps) {
  const [selectedTreatmentName, setSelectedTreatmentName] = useState('');
  const [selectedTreatmentPrice, setSelectedTreatmentPrice] = useState('');
  const [selectedTreatmentQty, setSelectedTreatmentQty] = useState(1);
  const [selectedTreatmentDate, setSelectedTreatmentDate] = useState('');

  const handleAddTreatment = (name = selectedTreatmentName, price = selectedTreatmentPrice) => {
    const nameTrimmed = name.trim();
    const priceNum = Number(price);
    if (!nameTrimmed || !price.trim() || !Number.isFinite(priceNum) || priceNum < 0) return;
    const qtyNum = Number(selectedTreatmentQty) || 1;

    const newItem: TreatmentItem = {
      id: Date.now(),
      description: nameTrimmed,
      quantity: qtyNum,
      unitPrice: priceNum,
      total: priceNum * qtyNum,
      date: selectedTreatmentDate || defaultDate,
    };

    setTreatmentItems((previous) => [...previous, newItem]);
    saveProcedureToCatalog(nameTrimmed, priceNum);

    setSelectedTreatmentName('');
    setSelectedTreatmentPrice('');
    setSelectedTreatmentQty(1);
  };

  return (
    <div className="space-y-5">
      {/* Registration / Consultation Fee Checkbox */}
      <div className="flex flex-col gap-4 border-b border-slate-200 pb-5 md:flex-row md:items-center md:justify-between text-sm">
        <div className="flex items-start gap-3">
          <input
            type="checkbox"
            aria-label="Add consultation fee"
            checked={applyConsultationCharge}
            onChange={(e) => {
              const checked = e.target.checked;
              setApplyConsultationCharge(checked);
              if (checked && (!consultationCharge || consultationCharge === 0)) {
                setConsultationCharge(isNewPatient ? 400 : 200);
              }
            }}
            className="mt-0.5 h-5 w-5 accent-emerald-600 cursor-pointer"
          />
          <div>
            <div className="flex flex-wrap items-center gap-2">
              <span className="text-base font-semibold text-slate-800">
                Add Consultation Fee
              </span>
              {setRepeatPatient && (
                <div className="inline-flex rounded-lg bg-slate-100 p-1">
                  <button
                    type="button"
                    onClick={(e) => {
                      e.stopPropagation();
                      setRepeatPatient(false);
                    }}
                    className={`px-3 py-1.5 rounded-md text-sm font-semibold transition cursor-pointer ${isNewPatient
                        ? 'bg-white text-emerald-800 shadow-xs'
                        : 'text-slate-600 hover:text-slate-900'
                      }`}
                  >
                    1st Visit
                  </button>
                  <button
                    type="button"
                    onClick={(e) => {
                      e.stopPropagation();
                      setRepeatPatient(true);
                    }}
                    className={`px-3 py-1.5 rounded-md text-sm font-semibold transition cursor-pointer ${!isNewPatient
                        ? 'bg-white text-emerald-800 shadow-xs'
                        : 'text-slate-600 hover:text-slate-900'
                      }`}
                  >
                    Repeat Patient
                  </button>
                </div>
              )}
            </div>
            <p className="text-sm text-slate-500 mt-1">
              This amount is saved with the prescription and carried into the billing queue.
            </p>
          </div>
        </div>

        {applyConsultationCharge && (
          <div className="flex items-center gap-2">
            <label htmlFor="consultation-charge" className="font-semibold text-slate-600">Charge (₹)</label>
            <input
              id="consultation-charge"
              type="number"
              min="0"
              value={consultationCharge || ''}
              onChange={(e) => setConsultationCharge(Math.max(0, parseFloat(e.target.value) || 0))}
              className="h-11 w-28 rounded-lg border border-slate-300 px-3 text-base font-semibold text-slate-900 focus:border-emerald-500 focus:ring-1 focus:ring-emerald-500 outline-none"
            />
          </div>
        )}
      </div>

      {/* Procedure Entry Row */}
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-12 lg:items-end">
        <div className="lg:col-span-5">
          <label className="block text-sm font-semibold text-slate-700 mb-1.5">
            Treatment / Procedure Name
          </label>
          <input
            type="text"
            list="clinical-procedure-datalist"
            value={selectedTreatmentName}
            onChange={(e) => {
              const val = e.target.value;
              setSelectedTreatmentName(val);
              const matched = dentalProcedures.find(
                (p) => p.name.toLowerCase() === val.trim().toLowerCase()
              );
              if (matched && matched.price > 0) {
                handleAddTreatment(matched.name, String(matched.price));
              }
            }}
            onKeyDown={(e) => {
              if (e.key === 'Enter' && selectedTreatmentName.trim()) {
                e.preventDefault();
                handleAddTreatment();
              }
            }}
            placeholder="Type or select a procedure"
            className="h-12 w-full min-w-0 px-3 border border-slate-300 rounded-lg text-base text-slate-800 bg-white outline-none focus:border-emerald-500 focus:ring-1 focus:ring-emerald-500"
          />
          <datalist id="clinical-procedure-datalist">
            {dentalProcedures.map((proc) => (
              <option key={proc.id} value={proc.name}>
                ₹{proc.price}
              </option>
            ))}
          </datalist>
        </div>

        <div className="lg:col-span-2">
          <label className="block text-sm font-semibold text-slate-700 mb-1.5">Charge (₹)</label>
          <input
            type="number"
            min="0"
            value={selectedTreatmentPrice}
            onChange={(e) => setSelectedTreatmentPrice(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                e.preventDefault();
                handleAddTreatment();
              }
            }}
            placeholder="0"
            className="h-12 w-full min-w-0 px-3 border border-slate-300 rounded-lg text-base text-slate-800 bg-white outline-none focus:border-emerald-500 focus:ring-1 focus:ring-emerald-500"
          />
        </div>

        <div className="lg:col-span-2">
          <label className="block text-sm font-semibold text-slate-700 mb-1.5">Qty</label>
          <input
            type="number"
            min="1"
            value={selectedTreatmentQty}
            onChange={(e) => setSelectedTreatmentQty(Math.max(1, parseInt(e.target.value, 10) || 1))}
            className="h-12 w-full min-w-0 px-3 border border-slate-300 rounded-lg text-base text-slate-800 bg-white outline-none focus:border-emerald-500 focus:ring-1 focus:ring-emerald-500"
          />
        </div>

        <div className="lg:col-span-2">
          <label className="block text-sm font-semibold text-slate-700 mb-1.5">Date</label>
          <input
            type="date"
            value={selectedTreatmentDate || defaultDate}
            onChange={(e) => setSelectedTreatmentDate(e.target.value)}
            className="h-12 w-full min-w-0 px-3 border border-slate-300 rounded-lg text-base text-slate-800 bg-white outline-none focus:border-emerald-500 focus:ring-1 focus:ring-emerald-500 cursor-pointer"
          />
        </div>

        <div className="lg:col-span-1">
          <button
            type="button"
            onClick={() => handleAddTreatment()}
            disabled={!selectedTreatmentName.trim() || !selectedTreatmentPrice.trim() || !Number.isFinite(Number(selectedTreatmentPrice)) || Number(selectedTreatmentPrice) < 0}
            className="h-12 w-full px-3 bg-emerald-700 hover:bg-emerald-800 disabled:opacity-50 text-white rounded-lg font-semibold text-sm cursor-pointer transition"
          >
            + Add
          </button>
        </div>
      </div>

      {/* Treatment Items Table */}
      <div className="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <div className="flex items-center justify-between border-b border-slate-200 px-4 py-3">
          <h4 className="text-sm font-semibold text-slate-800">Procedures added</h4>
          <span className="text-sm text-slate-500">{treatmentItems.length} {treatmentItems.length === 1 ? 'procedure' : 'procedures'}</span>
        </div>
        <div className="overflow-x-auto">
          <table className="w-full min-w-[640px] text-sm">
            <thead className="bg-slate-50 text-left text-xs font-semibold text-slate-500">
              <tr>
                <th scope="col" className="px-4 py-3">Treatment</th>
                <th scope="col" className="px-4 py-3 text-right">Charge</th>
                <th scope="col" className="px-4 py-3 text-center">Qty</th>
                <th scope="col" className="px-4 py-3">Date</th>
                <th scope="col" className="px-4 py-3 text-right">Total</th>
                <th scope="col" className="px-4 py-3"><span className="sr-only">Remove</span></th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {treatmentItems.length === 0 && (
                <tr><td colSpan={6} className="px-4 py-8 text-center text-slate-500">No procedures added yet.</td></tr>
              )}
              {treatmentItems.map((item, index) => (
                <tr key={item.id || index} className="hover:bg-slate-50/70">
                  <td className="px-4 py-4 font-semibold text-slate-800">{item.description}</td>
                  <td className="px-4 py-4 text-right tabular-nums text-slate-700">₹{item.unitPrice}</td>
                  <td className="px-4 py-4 text-center tabular-nums text-slate-700">{item.quantity}</td>
                  <td className="px-4 py-4 text-slate-500">{item.date || defaultDate}</td>
                  <td className="px-4 py-4 text-right font-semibold tabular-nums text-slate-900">₹{item.total}</td>
                  <td className="px-4 py-4 text-right">
                    <button
                      type="button"
                      onClick={() => setTreatmentItems((prev) => prev.filter((_, i) => i !== index))}
                      aria-label={`Remove ${item.description}`}
                      className="rounded-md px-2 py-1 text-sm font-medium text-rose-600 hover:bg-rose-50 hover:text-rose-700 cursor-pointer"
                    >
                      <Trash2 className="h-4 w-4" aria-hidden="true" />
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}
