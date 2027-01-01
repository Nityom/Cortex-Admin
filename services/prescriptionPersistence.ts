import { deductMedicineStock, Medicine } from './medicine';
import { getEnabledConsumablesForDeduction } from './consumables';
import { deductInventoryStock } from './inventory';
import { deductStockForTreatments } from './treatmentLinks';
import { materialTransactionService } from './registers';
import { createBill, updateBill, getBillByPrescriptionId, Bill } from './bills';
import { MedicineEntry } from './prescription';
import { TreatmentItem } from '@/components/prescription/PrescriptionProcedureSection';

export async function autoRecordMedicineStock(
  medicines: MedicineEntry[],
  medicineOptions: Medicine[]
): Promise<void> {
  if (!medicines || medicines.length === 0) return;
  try {
    const quantitiesByName = new Map<string, { name: string; quantity: number }>();

    for (const med of medicines) {
      if (!med.name || !med.name.trim()) continue;
      const detail = medicineOptions.find(
        (m) => m.name.toLowerCase() === med.name.toLowerCase()
      );
      if (!detail || !detail.id) continue;
      if (detail.quantity !== undefined && detail.quantity !== null && detail.quantity > 0) {
        const quantity =
          med.quantity && med.quantity > 0
            ? med.quantity
            : (() => {
                const match = (med.dosage || '').toString().match(/[\d.]+/);
                return match ? parseFloat(match[0]) : 1;
              })();
        if (quantity > 0) {
          const key = detail.name.trim().toLowerCase();
          const existing = quantitiesByName.get(key);
          if (existing) {
            existing.quantity += quantity;
          } else {
            quantitiesByName.set(key, { name: detail.name, quantity });
          }
        }
      }
    }

    const itemsToDeduct = Array.from(quantitiesByName.values());
    if (itemsToDeduct.length > 0) {
      await deductMedicineStock(itemsToDeduct);
    }
  } catch (err) {
    console.error('Error during medicine sales recording:', err);
  }
}

export async function deductPrescriptionConsumables(
  patientName: string,
  isEditMode: boolean
): Promise<void> {
  if (isEditMode) return;
  try {
    const consumableItems = await getEnabledConsumablesForDeduction();
    if (!consumableItems || consumableItems.length === 0) return;

    const deductionResults = await deductInventoryStock(consumableItems);
    const today = new Date().toISOString().split('T')[0];

    const usagePromises = consumableItems.map(async (item) => {
      const result = deductionResults.find((r) => r.name === item.name && r.status === 'success');
      if (result) {
        try {
          const itemRate = (result as any).rate || 0;
          await materialTransactionService.record({
            material_name: item.name,
            subdivision: 'Consumable',
            transaction_type: 'USAGE',
            quantity: item.quantity,
            rate: itemRate,
            transaction_date: today,
            notes: `Used during consultation for ${patientName}`,
          });
        } catch (err) {
          console.warn(`Usage log skipped for ${item.name}:`, err);
        }
      }
    });
    await Promise.allSettled(usagePromises);
  } catch (err) {
    console.error('Error deducting consumable items:', err);
  }
}

export async function deductPrescriptionTreatments(
  treatmentItems: TreatmentItem[],
  patientName: string,
  prescriptionId: string,
  prescriptionDate?: string
): Promise<void> {
  if (!treatmentItems || treatmentItems.length === 0) return;
  try {
    const treatmentsToDeduct = treatmentItems
      .filter((t) => t.description && t.description.trim())
      .map((t) => ({
        name: t.description.trim(),
        quantity: Number(t.quantity) || 1,
      }));

    if (treatmentsToDeduct.length > 0) {
      await deductStockForTreatments(
        treatmentsToDeduct,
        patientName,
        prescriptionId,
        prescriptionDate
      );
    }
  } catch (err) {
    console.error('Error auto-deducting treatment inventory materials:', err);
  }
}

export interface SyncPrescriptionBillParams {
  prescriptionId: string;
  patientId?: string;
  referenceNumber: string;
  isNewPatient: boolean;
  applyConsultationCharge: boolean;
  consultationCharge: number;
  treatmentItems: TreatmentItem[];
  treatmentDiscount: number | string;
}

export async function syncPrescriptionBill(params: SyncPrescriptionBillParams): Promise<void> {
  const {
    prescriptionId,
    patientId,
    referenceNumber,
    applyConsultationCharge,
    consultationCharge,
    treatmentItems,
    treatmentDiscount,
  } = params;

  try {
    const fee = applyConsultationCharge ? Number(consultationCharge) || 0 : 0;

    const treatmentDoneItems = treatmentItems.map((item, idx) => ({
      id: idx + 2,
      description: item.description,
      quantity: item.quantity,
      unit_price: item.unitPrice,
      total: item.unitPrice * item.quantity,
      item_type: 'procedure' as const,
      date: item.date,
    }));

    const treatmentTotal = treatmentDoneItems.reduce((s, i) => s + i.total, 0);
    const gross = fee + treatmentTotal;
    const disc = Math.min(Number(treatmentDiscount) || 0, gross);
    const total = Math.max(0, gross - disc);

    const billItems = [
      ...(fee > 0
        ? [
            {
              id: 1,
              description: 'Consultation Fee',
              quantity: 1,
              unit_price: fee,
              total: fee,
              item_type: 'consultation' as const,
            },
          ]
        : []),
      ...treatmentDoneItems,
    ];

    // A failed lookup must not be mistaken for an absent bill.
    const existingBill = await getBillByPrescriptionId(prescriptionId);

    if (existingBill && existingBill.id) {
      await updateBill(existingBill.id, {
        total_amount: total,
        discount_amount: disc,
        items: billItems,
      });
    } else {
      const billData: Bill = {
        prescription_id: prescriptionId,
        patient_id: patientId || '',
        reference_number: referenceNumber || '',
        total_amount: total,
        paid_amount: 0,
        payment_status: 'PENDING',
        discount_amount: disc,
        items: billItems,
      };
      await createBill(billData);
    }
  } catch (err) {
    console.error('Failed to auto-create or update bill:', err);
    throw new Error('Prescription saved, but its bill could not be saved. Please retry before collecting payment.');
  }
}

import { opdQueueService } from './opdQueue';

export function updateLocalOpdQueue(
  opdVisitId?: string,
  referenceNumber?: string,
  phoneNumber?: string
): void {
  if (typeof window === 'undefined' || !opdVisitId) return;
  try {
    const raw = localStorage.getItem('cortex_opd_queue_v1');
    if (!raw) return;
    const q = JSON.parse(raw);
    let matched = false;
    let matchedId = '';
    const updated = q.map((item: any) => {
      const isMatch = item.id === opdVisitId && (!referenceNumber || item.uhid === referenceNumber);
      if (isMatch) {
        matched = true;
        matchedId = item.id;
        return { ...item, status: 'Completed' };
      }
      return item;
    });
    if (matched) {
      localStorage.setItem('cortex_opd_queue_v1', JSON.stringify(updated));
      window.dispatchEvent(new Event('storage'));
      window.dispatchEvent(new CustomEvent('cortex_queue_updated'));
      if (matchedId) {
        opdQueueService.updateStatus(matchedId, 'Completed').catch((e) => {
          console.warn('Could not sync completed status to Convex opd_queue:', e);
        });
      }
    }
  } catch (err) {
    console.warn('Could not update local OPD queue status to Completed:', err);
  }
}
