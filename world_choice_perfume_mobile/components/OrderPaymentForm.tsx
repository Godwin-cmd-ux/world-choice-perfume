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
  /** Amount due — the order total. */
  total: number;
  accent?: string;
}

interface Row {
  method: PaymentMethod;
  amount: string;
}

const money = (n: number) => 'TZS ' + n.toLocaleString('en-US');

/**
 * Order-serve payment block. Same single / split payment options and the same
 * validation as the sale checkout (payment_mode single|multi, payments rows).
 */
export const OrderPaymentForm = forwardRef<OrderPaymentHandle, Props>(function OrderPaymentForm(
  { total, accent = '#F89A1E' },
  ref,
) {
  const [mode, setMode] = useState<PaymentMode>('single');
  const [singleMethod, setSingleMethod] = useState<PaymentMethod>('cash');
  const [rows, setRows] = useState<Row[]>([{ method: 'cash', amount: '' }]);

  const sum = rows.reduce((acc, r) => acc + (parseFloat(r.amount || '0') || 0), 0);
  const mismatch = mode === 'multi' && Math.abs(sum - total) > 0.01;

  const updateRow = (index: number, patch: Partial<Row>) => {
    setRows((prev) => prev.map((r, i) => (i === index ? { ...r, ...patch } : r)));
  };

  useImperativeHandle(ref, () => ({
    validate: () => {
      if (mode === 'single') return null;
      if (Math.abs(sum - total) > 0.01) {
        return `Payment breakdown (${sum.toLocaleString('en-US')}) must equal the sale total (${total.toLocaleString('en-US')}).`;
      }
      return null;
    },
    getPayload: () => {
      if (mode === 'single') {
        return { payment_mode: 'single', payments: [{ method: singleMethod }] };
      }
      return {
        payment_mode: 'multi',
        payments: rows.map((r) => ({ method: r.method, amount: parseFloat(r.amount || '0') || 0 })),
      };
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
        {(['single', 'multi'] as PaymentMode[]).map((m) => (
          <Pressable
            key={m}
            onPress={() => setMode(m)}
            style={[styles.modeBtn, mode === m && { borderColor: accent, backgroundColor: accent + '18' }]}
            accessibilityRole="button"
          >
            <Text style={[styles.modeText, mode === m && { color: accent, fontWeight: '700' }]}>
              {m === 'single' ? 'Single Payment' : 'Multi Payment'}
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
            onPress={() => setRows((prev) => [...prev, { method: 'mobile_payment', amount: '' }])}
            style={styles.addBtn}
            accessibilityRole="button"
          >
            <Text style={[styles.addText, { color: accent }]}>+ Add Payment</Text>
          </Pressable>
          <View style={styles.dueRow}>
            <Text style={styles.muted}>Payment Total</Text>
            <Text style={[styles.dueValue, mismatch && { color: '#DC2626' }]}>{money(sum)}</Text>
          </View>
          {mismatch ? <Text style={styles.warn}>Payment total must equal the order total.</Text> : null}
        </View>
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
  modeRow: { flexDirection: 'row', gap: 8, marginBottom: 8 },
  modeBtn: {
    flex: 1,
    borderWidth: 1,
    borderColor: COLORS.border ?? '#E5E7EB',
    borderRadius: RADIUS.md,
    paddingVertical: 8,
    alignItems: 'center',
  },
  modeText: { fontSize: 13, color: COLORS.text ?? '#111827' },
  chipRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  chip: {
    borderWidth: 1,
    borderColor: COLORS.border ?? '#E5E7EB',
    borderRadius: RADIUS.md,
    paddingVertical: 8,
    paddingHorizontal: 12,
  },
  chipText: { fontSize: 12, color: COLORS.text ?? '#111827' },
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
});
