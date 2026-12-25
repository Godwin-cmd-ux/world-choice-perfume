import { forwardRef, useImperativeHandle, useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import {
  PAYMENT_METHODS,
  type PaymentMethod,
  type PaymentMode,
  type PaymentPayload,
} from '../lib/orderPayment';
import { COLORS, RADIUS } from '../lib/theme';

export interface OrderPaymentHandle {
  /** Client-side mirror of the server rule; returns an error text or null. */
  validate: () => string | null;
  getPayload: () => PaymentPayload;
}

interface Props {
  /** Amount due — the order or sale total. */
  total: number;
  accent?: string;
  /** Loyal Customer flag: partial payment and Create Bill are offered only then. */
  isLoyal?: boolean;
}

interface Row {
  method: PaymentMethod;
  amount: string;
}

type Kind = 'full' | 'partial' | 'bill';

const money = (n: number) => 'TZS ' + n.toLocaleString('en-US');

/**
 * Sale and order-serve payment block. Same single / split payment options as
 * the website, plus the Loyal Customer choices: full payment, partial payment
 * (pay part now, keep the balance on the invoice) and Create Bill (credit,
 * nothing collected now). The server re-checks loyalty, amounts and balance.
 */
export const OrderPaymentForm = forwardRef<OrderPaymentHandle, Props>(function OrderPaymentForm(
  { total, accent = '#F89A1E', isLoyal = false },
  ref,
) {
  const [kind, setKind] = useState<Kind>('full');
  const [initial, setInitial] = useState('');
  const [mode, setMode] = useState<PaymentMode>('single');
  const [singleMethod, setSingleMethod] = useState<PaymentMethod>('cash');
  const [rows, setRows] = useState<Row[]>([{ method: 'cash', amount: '' }]);

  // Credit and partial payment are for Loyal Customers only.
  const effectiveKind: Kind = isLoyal ? kind : 'full';
  const initialNumber = parseFloat(initial || '0') || 0;
  const target = effectiveKind === 'partial' ? initialNumber : total;
  const sum = rows.reduce((acc, r) => acc + (parseFloat(r.amount || '0') || 0), 0);
  const mismatch = effectiveKind !== 'bill' && mode === 'multi' && Math.abs(sum - target) > 0.01;
  const partialInvalid =
    effectiveKind === 'partial' && (initialNumber <= 0.005 || initialNumber >= total - 0.005);
  const balance = Math.max(0, total - initialNumber);

  const updateRow = (index: number, patch: Partial<Row>) => {
    setRows((prev) => prev.map((r, i) => (i === index ? { ...r, ...patch } : r)));
  };

  const pickKind = (next: Kind) => {
    if (next !== 'full' && !isLoyal) return;
    setKind(next);
  };

  useImperativeHandle(ref, () => ({
    validate: () => {
      if (effectiveKind === 'bill') {
        return isLoyal ? null : 'Only a Loyal Customer can be billed.';
      }
      if (effectiveKind === 'partial') {
        if (!isLoyal) return 'Only a Loyal Customer can make a partial payment.';
        if (initialNumber <= 0) return 'Enter the amount the customer is paying now.';
        if (initialNumber >= total - 0.005) {
          return 'Partial payment must be less than the full total. Use Full Payment for the full amount.';
        }
      }
      if (mode === 'multi' && Math.abs(sum - target) > 0.01) {
        return `Payment breakdown (${sum.toLocaleString('en-US')}) must equal the ${effectiveKind === 'partial' ? 'amount paying now' : 'sale total'} (${target.toLocaleString('en-US')}).`;
      }
      return null;
    },
    getPayload: () => {
      if (effectiveKind === 'bill') {
        return { create_bill: true };
      }
      const payment: PaymentPayload =
        mode === 'single'
          ? { payment_mode: 'single', payments: [{ method: singleMethod }] }
          : {
              payment_mode: 'multi',
              payments: rows.map((r) => ({ method: r.method, amount: parseFloat(r.amount || '0') || 0 })),
            };
      if (effectiveKind === 'partial') {
        return { partial_payment: true, initial_payment: initialNumber, ...payment };
      }
      return payment;
    },
  }));

  return (
    <View style={styles.wrap}>
      <Text style={styles.title}>Payment Method</Text>
      <View style={styles.dueRow}>
        <Text style={styles.muted}>Amount due</Text>
        <Text style={styles.dueValue}>{money(total)}</Text>
      </View>

      <View style={styles.modeRow}>
        {(['full', 'partial', 'bill'] as Kind[])
          .filter((k) => k === 'full' || isLoyal)
          .map((k) => (
            <Pressable
              key={k}
              onPress={() => pickKind(k)}
              style={[styles.modeBtn, effectiveKind === k && { borderColor: accent, backgroundColor: accent + '18' }]}
              accessibilityRole="button"
            >
              <Text style={[styles.modeText, effectiveKind === k && { color: accent, fontWeight: '700' }]}>
                {k === 'full' ? 'Full Payment' : k === 'partial' ? 'Partial Payment' : 'Create Bill'}
              </Text>
            </Pressable>
          ))}
      </View>

      {!isLoyal ? (
        <Text style={styles.hint}>
          Partial payment and Create Bill are only for Loyal Customers. Ordinary customers pay the full amount.
        </Text>
      ) : null}

      {effectiveKind === 'bill' ? (
        <Text style={styles.hint}>
          Credit bill — no payment is collected now. The full amount stays as an outstanding balance on the invoice.
        </Text>
      ) : (
        <>
          {effectiveKind === 'partial' ? (
            <View style={styles.partialBox}>
              <Text style={styles.label}>Amount paying now</Text>
              <TextInput
                value={initial}
                onChangeText={(v) => setInitial(v.replace(/[^0-9.]/g, ''))}
                placeholder="0"
                placeholderTextColor={COLORS.textMuted}
                keyboardType="decimal-pad"
                style={styles.amountInput}
              />
              <View style={styles.dueRow}>
                <Text style={styles.muted}>Paid now</Text>
                <Text style={[styles.dueValue, { color: accent }]}>{money(initialNumber)}</Text>
              </View>
              <View style={styles.dueRow}>
                <Text style={styles.muted}>Balance later</Text>
                <Text style={[styles.dueValue, partialInvalid && { color: '#DC2626' }]}>{money(balance)}</Text>
              </View>
              {partialInvalid ? (
                <Text style={styles.warn}>Enter an amount above zero and below the full total.</Text>
              ) : null}
            </View>
          ) : null}

          <View style={styles.subModeRow}>
            {(['single', 'multi'] as PaymentMode[]).map((m) => (
              <Pressable
                key={m}
                onPress={() => setMode(m)}
                style={[styles.subModeBtn, mode === m && { borderColor: accent, backgroundColor: accent + '18' }]}
                accessibilityRole="button"
              >
                <Text style={[styles.subModeText, mode === m && { color: accent, fontWeight: '700' }]}>
                  {m === 'single' ? 'Single Payment' : 'Split Payment'}
                </Text>
              </Pressable>
            ))}
          </View>

          {mode === 'single' ? (
            <View style={styles.chipRow}>
              {PAYMENT_METHODS.map((m) => (
                <Pressable
                  key={m.key}
                  onPress={() => setSingleMethod(m.key)}
                  style={[styles.chip, singleMethod === m.key && { borderColor: accent, backgroundColor: accent + '18' }]}
                  accessibilityRole="button"
                >
                  <Text style={[styles.chipText, singleMethod === m.key && { color: accent, fontWeight: '700' }]}>
                    {m.label}
                  </Text>
                </Pressable>
              ))}
            </View>
          ) : (
            <View>
              {rows.map((row, index) => (
                <View key={index} style={styles.splitRow}>
                  <View style={styles.methodChips}>
                    {PAYMENT_METHODS.map((m) => (
                      <Pressable
                        key={m.key}
                        onPress={() => updateRow(index, { method: m.key })}
                        style={[styles.smallChip, row.method === m.key && { borderColor: accent, backgroundColor: accent + '18' }]}
                        accessibilityRole="button"
                      >
                        <Text style={[styles.chipText, row.method === m.key && { color: accent, fontWeight: '700' }]}>
                          {m.label}
                        </Text>
                      </Pressable>
                    ))}
                  </View>
                  <View style={styles.amountRow}>
                    <TextInput
                      value={row.amount}
                      onChangeText={(v) => updateRow(index, { amount: v.replace(/[^0-9.]/g, '') })}
                      placeholder="Amount"
                      placeholderTextColor={COLORS.textMuted}
                      keyboardType="decimal-pad"
                      style={styles.amountInput}
                    />
                    {rows.length > 1 ? (
                      <Pressable
                        onPress={() => setRows((prev) => prev.filter((_, i) => i !== index))}
                        style={styles.removeBtn}
                        accessibilityRole="button"
                        accessibilityLabel="Remove payment row"
                      >
                        <Text style={styles.removeText}>×</Text>
                      </Pressable>
                    ) : null}
                  </View>
                </View>
              ))}
              <Pressable
                onPress={() => setRows((prev) => [...prev, { method: 'mpesa', amount: '' }])}
                style={styles.addBtn}
                accessibilityRole="button"
              >
                <Text style={[styles.addText, { color: accent }]}>+ Add Payment</Text>
              </Pressable>
              <View style={styles.dueRow}>
                <Text style={styles.muted}>Payment Total</Text>
                <Text style={[styles.dueValue, mismatch && { color: '#DC2626' }]}>{money(sum)}</Text>
              </View>
              {mismatch ? (
                <Text style={styles.warn}>
                  Payment total must equal the {effectiveKind === 'partial' ? 'amount paying now' : 'order total'}.
                </Text>
              ) : null}
            </View>
          )}
        </>
      )}
    </View>
  );
});

const styles = StyleSheet.create({
  wrap: {
    marginTop: 10,
    paddingTop: 10,
    borderTopWidth: 1,
    borderTopColor: COLORS.border ?? '#E5E7EB',
  },
  title: { fontSize: 14, fontWeight: '700', color: COLORS.text ?? '#111827', marginBottom: 6 },
  dueRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginTop: 6 },
  muted: { fontSize: 12, color: COLORS.textMuted ?? '#6B7280' },
  dueValue: { fontSize: 15, fontWeight: '700', color: COLORS.text ?? '#111827' },
  modeRow: { flexDirection: 'row', gap: 8, marginBottom: 8, marginTop: 6, flexWrap: 'wrap' },
  modeBtn: {
    flexGrow: 1,
    borderWidth: 1,
    borderColor: COLORS.border ?? '#E5E7EB',
    borderRadius: RADIUS.md,
    paddingVertical: 8,
    paddingHorizontal: 10,
    alignItems: 'center',
  },
  modeText: { fontSize: 12.5, color: COLORS.text ?? '#111827' },
  subModeRow: { flexDirection: 'row', gap: 8, marginBottom: 8 },
  subModeBtn: {
    flex: 1,
    borderWidth: 1,
    borderColor: COLORS.border ?? '#E5E7EB',
    borderRadius: RADIUS.md,
    paddingVertical: 7,
    alignItems: 'center',
  },
  subModeText: { fontSize: 12, color: COLORS.text ?? '#111827' },
  chipRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  chip: {
    borderWidth: 1,
    borderColor: COLORS.border ?? '#E5E7EB',
    borderRadius: RADIUS.md,
    paddingVertical: 8,
    paddingHorizontal: 12,
  },
  chipText: { fontSize: 12, color: COLORS.text ?? '#111827' },
  label: { fontSize: 12, fontWeight: '700', color: COLORS.text ?? '#111827', marginBottom: 4 },
  partialBox: {
    borderWidth: 1,
    borderColor: '#3B82F6',
    backgroundColor: 'rgba(59,130,246,0.08)',
    borderRadius: RADIUS.md,
    padding: 10,
    marginBottom: 10,
  },
  splitRow: {
    borderWidth: 1,
    borderColor: COLORS.border ?? '#E5E7EB',
    borderRadius: RADIUS.md,
    padding: 8,
    marginBottom: 8,
    gap: 6,
  },
  methodChips: { flexDirection: 'row', flexWrap: 'wrap', gap: 6 },
  smallChip: {
    borderWidth: 1,
    borderColor: COLORS.border ?? '#E5E7EB',
    borderRadius: 8,
    paddingVertical: 5,
    paddingHorizontal: 8,
  },
  amountRow: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  amountInput: {
    flex: 1,
    borderWidth: 1,
    borderColor: COLORS.border ?? '#E5E7EB',
    borderRadius: 8,
    paddingHorizontal: 10,
    paddingVertical: 7,
    fontSize: 13,
    color: COLORS.text ?? '#111827',
  },
  removeBtn: { paddingHorizontal: 8, paddingVertical: 4 },
  removeText: { fontSize: 20, color: '#DC2626', fontWeight: '700' },
  addBtn: { paddingVertical: 4, marginBottom: 4 },
  addText: { fontSize: 12, fontWeight: '600' },
  warn: { fontSize: 11, color: '#DC2626', marginTop: 4 },
  hint: { fontSize: 11.5, color: COLORS.textMuted ?? '#6B7280', marginBottom: 8, lineHeight: 16 },
});
