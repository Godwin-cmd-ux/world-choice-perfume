import { router, useLocalSearchParams } from 'expo-router';
import * as Crypto from 'expo-crypto';
import { useEffect, useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { AuthField, Banner } from './authkit';
import { AdminPage, BusyOverlay, Chip, ChipRow, DataCard, GroupLabel, KV, useAsyncData } from './adminkit';
import { ErrorView, GoldButton, LoadingView } from './ui';
import { formatDateTime, formatMoney } from '../lib/format';
import {
  fetchPayableInvoice,
  payInvoice,
  type InvoiceRolePrefix,
  type PayableInvoiceResponse,
} from '../lib/invoicePay';
import { PAYMENT_METHODS, paymentMethodLabel, type PaymentMethod, type PaymentMode } from '../lib/orderPayment';
import { staffSession } from '../lib/staffSession';
import { COLORS, RADIUS } from '../lib/theme';

interface SplitRow {
  method: PaymentMethod;
  amount: string;
  reference: string;
}

const money = (n: number | string | null | undefined) => formatMoney(Number(n ?? 0));

function statusKey(status?: string | null): string {
  const value = String(status ?? '').toLowerCase();
  if (value === 'paid' || value === 'completed') return 'PAID';
  if (value === 'partially_paid' || value === 'partial') return 'PARTIALLY PAID';
  return 'PENDING';
}

/**
 * The mobile twin of the website's PAY INVOICE screen. It shows the invoice's
 * real financial position (payments already received, balance) and collects
 * either one payment or a split across methods. A partial payment is allowed,
 * but never more than the outstanding balance. The server re-checks every
 * amount, role rule and Loyal Customer rule.
 */
export function InvoicePayScreen({
  rolePrefix,
  accent,
  menuOpen,
  eyebrow = 'Pay Invoice',
}: {
  rolePrefix: InvoiceRolePrefix;
  accent: string;
  menuOpen?: () => void;
  eyebrow?: string;
}) {
  const { id } = useLocalSearchParams<{ id: string }>();
  const { data, error, loading, refreshing, sessionExpired, reload, refresh } = useAsyncData(
    () => fetchPayableInvoice(rolePrefix, id!),
    [rolePrefix, id],
  );

  const [current, setCurrent] = useState<PayableInvoiceResponse | null>(null);
  const [mode, setMode] = useState<PaymentMode>('single');
  const [amount, setAmount] = useState('');
  const [singleMethod, setSingleMethod] = useState<PaymentMethod>('cash');
  const [singleReference, setSingleReference] = useState('');
  const [rows, setRows] = useState<SplitRow[]>([{ method: 'cash', amount: '', reference: '' }]);
  const [notes, setNotes] = useState('');
  const [idempotencyKey, setIdempotencyKey] = useState('');
  const [busy, setBusy] = useState(false);
  const [submitError, setSubmitError] = useState<string | null>(null);
  const [success, setSuccess] = useState<string | null>(null);

  useEffect(() => {
    if (!data) return;
    setCurrent(data);
    setMode('single');
    setAmount(Number(data.invoice.balance ?? 0) > 0.005 ? String(data.invoice.balance) : '');
    setSingleMethod('cash');
    setSingleReference('');
    setRows([{ method: 'cash', amount: '', reference: '' }]);
    setNotes('');
    setIdempotencyKey(data.idempotency_key);
    setSubmitError(null);
    setSuccess(null);
  }, [data]);

  if (sessionExpired) {
    staffSession.clear();
    router.replace('/staff');
    return null;
  }

  const view = current ?? data;
  const invoice = view?.invoice;
  const sale = view?.sale;
  const balance = Number(invoice?.balance ?? 0);
  const amountNumber = parseFloat(amount || '0') || 0;
  const splitSum = rows.reduce((sum, row) => sum + (parseFloat(row.amount || '0') || 0), 0);
  const splitMismatch = mode === 'multi' && Math.abs(splitSum - amountNumber) > 0.01;
  const amountInvalid = amountNumber <= 0 || amountNumber > balance + 0.005;
  const canSubmit = Boolean(view && id && idempotencyKey) && !busy && !amountInvalid && !splitMismatch;

  const updateRow = (index: number, patch: Partial<SplitRow>) => {
    setRows((prev) => prev.map((row, i) => (i === index ? { ...row, ...patch } : row)));
  };

  const submit = async () => {
    if (!view || !id || busy) return;
    setSubmitError(null);
    setSuccess(null);

    if (amountNumber <= 0) {
      setSubmitError('Enter a payment amount greater than zero.');
      return;
    }
    if (amountNumber > balance + 0.005) {
      setSubmitError(`Payment cannot exceed the outstanding balance (${money(balance)}).`);
      return;
    }

    let payments: { method: PaymentMethod; amount?: number; reference?: string }[];
    if (mode === 'single') {
      payments = [{ method: singleMethod, reference: singleReference.trim() || undefined }];
    } else {
      const cleanRows = rows
        .filter((row) => row.amount.trim() !== '')
        .map((row) => ({
          method: row.method,
          amount: parseFloat(row.amount || '0') || 0,
          reference: row.reference.trim() || undefined,
        }));
      if (cleanRows.length === 0 || cleanRows.some((row) => row.amount <= 0)) {
        setSubmitError('Each split payment row must be greater than zero.');
        return;
      }
      const sum = cleanRows.reduce((total, row) => total + row.amount, 0);
      if (Math.abs(sum - amountNumber) > 0.01) {
        setSubmitError('The split payment rows must add up to the amount paying.');
        return;
      }
      payments = cleanRows;
    }

    setBusy(true);
    try {
      const res = await payInvoice(rolePrefix, id, {
        payment_mode: mode,
        amount: amountNumber,
        payments,
        idempotency_key: idempotencyKey,
        ...(notes.trim() ? { notes: notes.trim() } : {}),
      });
      const nextKey = Crypto.randomUUID();
      setCurrent((prev) =>
        prev
          ? {
              ...prev,
              invoice: res.invoice,
              can_pay: Number(res.invoice.balance ?? 0) > 0.005,
              idempotency_key: nextKey,
            }
          : prev,
      );
      setIdempotencyKey(nextKey);
      setSuccess(res.message);
      setAmount(Number(res.invoice.balance ?? 0) > 0.005 ? String(res.invoice.balance) : '');
      setSingleReference('');
      setRows([{ method: 'cash', amount: '', reference: '' }]);
      setNotes('');
    } catch (e) {
      setSubmitError((e as { message?: string }).message ?? 'The payment could not be recorded.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <AdminPage
      title={sale?.sale_number ? `Pay ${sale.sale_number}` : 'Pay Invoice'}
      eyebrow={eyebrow}
      accent={accent}
      onBack={() => router.back()}
      onMenu={menuOpen}
      refreshing={refreshing}
      onRefresh={refresh}
    >
      {error ? <Banner kind="error" message={error} actionLabel="Retry" onAction={reload} /> : null}
      {success ? <Banner kind="success" message={success} /> : null}
      {submitError ? <Banner kind="error" message={submitError} /> : null}

      {loading && !view ? (
        <LoadingView label="Loading invoice…" />
      ) : error && !view ? (
        <ErrorView message={error} onRetry={reload} />
      ) : view && invoice && sale ? (
        <>
          <DataCard
            title={money(invoice.total)}
            subtitle={sale.customer?.name ?? 'Walk-in customer'}
            badge={statusKey(invoice.payment_status)}
            badgeTone={invoice.payment_status === 'paid' ? 'success' : 'gold'}
          >
            <View>
              <KV label="Invoice" value={String(sale.sale_number ?? `#${sale.id}`)} />
              <KV label="Date" value={formatDateTime(sale.created_at)} />
              <KV label="Customer phone" value={sale.customer?.phone ?? null} />
              <KV label="Branch" value={sale.branch?.name ?? null} />
              <KV label="Total" value={money(invoice.total)} />
              <KV label="Paid so far" value={money(invoice.amount_paid)} tone="success" />
              <KV
                label="Outstanding balance"
                value={money(invoice.balance)}
                tone={balance > 0.005 ? 'warning' : 'success'}
              />
            </View>
          </DataCard>

          {balance <= 0.005 ? (
            <DataCard title="This invoice is fully paid" subtitle="No balance remains." badgeTone="success" />
          ) : (
            <>
              <GroupLabel>Payment</GroupLabel>
              <ChipRow>
                <Chip label="Single" active={mode === 'single'} onPress={() => setMode('single')} />
                <Chip label="Split" active={mode === 'multi'} onPress={() => setMode('multi')} />
              </ChipRow>

              <AuthField
                label="Amount paying (TZS)"
                value={amount}
                onChangeText={(v) => setAmount(v.replace(/[^0-9.]/g, ''))}
                placeholder="0"
                icon="cash-outline"
                keyboardType="decimal-pad"
              />
              <Text style={styles.hint}>
                Partial payments are allowed. The balance cannot go below zero.
              </Text>

              {mode === 'single' ? (
                <>
                  <GroupLabel>Method</GroupLabel>
                  <ChipRow>
                    {PAYMENT_METHODS.map((m) => (
                      <Chip
                        key={m.key}
                        label={m.label}
                        active={singleMethod === m.key}
                        onPress={() => setSingleMethod(m.key)}
                      />
                    ))}
                  </ChipRow>
                  <AuthField
                    label="Reference (optional)"
                    value={singleReference}
                    onChangeText={setSingleReference}
                    placeholder="Receipt, transaction or bank reference"
                    icon="document-text-outline"
                  />
                </>
              ) : (
                <>
                  <GroupLabel>Split payment rows</GroupLabel>
                  {rows.map((row, index) => (
                    <View key={index} style={styles.splitRow}>
                      <ChipRow>
                        {PAYMENT_METHODS.map((m) => (
                          <Chip
                            key={m.key}
                            label={m.label}
                            active={row.method === m.key}
                            onPress={() => updateRow(index, { method: m.key })}
                          />
                        ))}
                      </ChipRow>
                      <View style={styles.amountRow}>
                        <TextInput
                          value={row.amount}
                          onChangeText={(v) => updateRow(index, { amount: v.replace(/[^0-9.]/g, '') })}
                          placeholder="Amount"
                          placeholderTextColor={COLORS.textMuted}
                          keyboardType="decimal-pad"
                          style={styles.input}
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
                      <TextInput
                        value={row.reference}
                        onChangeText={(v) => updateRow(index, { reference: v })}
                        placeholder="Reference (optional)"
                        placeholderTextColor={COLORS.textMuted}
                        style={styles.input}
                      />
                    </View>
                  ))}
                  <Pressable
                    onPress={() => setRows((prev) => [...prev, { method: 'mobile_payment', amount: '', reference: '' }])}
                    style={styles.addRow}
                    accessibilityRole="button"
                  >
                    <Text style={[styles.addRowText, { color: accent }]}>+ Add payment row</Text>
                  </Pressable>
                  <View style={styles.splitTotalRow}>
                    <Text style={styles.muted}>Split total</Text>
                    <Text style={[styles.splitTotal, splitMismatch && { color: COLORS.danger }]}>
                      {money(splitSum)} of {money(amountNumber)}
                    </Text>
                  </View>
                  {splitMismatch ? (
                    <Text style={styles.errorText}>Payment rows must equal the amount paying.</Text>
                  ) : null}
                </>
              )}

              <AuthField
                label="Notes (optional)"
                value={notes}
                onChangeText={setNotes}
                placeholder="Anything to remember about this payment"
                icon="create-outline"
              />

              <GoldButton
                label={busy ? 'Recording…' : `Record payment · ${money(amountNumber)}`}
                icon="checkmark-circle-outline"
                loading={busy}
                disabled={!canSubmit}
                onPress={submit}
                style={{ marginTop: 14 }}
              />
            </>
          )}

          {invoice.payments.length > 0 ? (
            <>
              <GroupLabel>Payment history</GroupLabel>
              {invoice.payments.map((payment, index) => (
                <DataCard
                  key={String(payment.id ?? index)}
                  title={money(payment.amount)}
                  subtitle={`${paymentMethodLabel(payment.method as PaymentMethod)} · ${formatDateTime(
                    payment.paid_at ?? payment.created_at,
                  )}`}
                  badge={String(payment.status ?? 'confirmed').toUpperCase()}
                  badgeTone={String(payment.status ?? 'confirmed') === 'confirmed' ? 'success' : 'gold'}
                  lines={[payment.reference ? `Reference: ${payment.reference}` : null].filter(Boolean) as string[]}
                />
              ))}
            </>
          ) : null}
        </>
      ) : null}

      <BusyOverlay visible={busy} label="Recording payment…" />
    </AdminPage>
  );
}

const styles = StyleSheet.create({
  hint: { color: COLORS.textMuted, fontSize: 12, marginTop: -4, marginBottom: 10 },
  splitRow: {
    borderWidth: 1,
    borderColor: COLORS.border,
    borderRadius: RADIUS.md,
    padding: 10,
    marginBottom: 8,
    gap: 8,
    backgroundColor: COLORS.bgRaised,
  },
  amountRow: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  input: {
    flex: 1,
    borderWidth: 1,
    borderColor: COLORS.border,
    borderRadius: 8,
    paddingHorizontal: 10,
    paddingVertical: 8,
    fontSize: 13,
    color: COLORS.text,
    backgroundColor: COLORS.surface,
  },
  removeBtn: { paddingHorizontal: 10, paddingVertical: 4 },
  removeText: { fontSize: 21, color: COLORS.danger, fontWeight: '700' },
  addRow: { paddingVertical: 5, marginBottom: 4, alignSelf: 'flex-start' },
  addRowText: { fontSize: 13, fontWeight: '700' },
  splitTotalRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 8 },
  muted: { fontSize: 12, color: COLORS.textMuted },
  splitTotal: { fontSize: 14, fontWeight: '700', color: COLORS.text },
  errorText: { fontSize: 12, color: COLORS.danger, marginBottom: 8 },
});
