import { router } from 'expo-router';
import { useMemo, useRef, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { AuthField, Banner } from '../../components/authkit';
import { AdminPage, BusyOverlay, Chip, ChipRow, GroupLabel, StatGrid, StatTile, useAsyncData, messageOf } from '../../components/adminkit';
import { EmptyView, ErrorView, LoadingView } from '../../components/ui';
import { createSale, fetchSaleOptions, type SmSaleFields, type SmVarietyBuckets } from '../../lib/smApi';
import { BUTTON, COLORS, RADIUS, SM_ACCENT } from '../../lib/theme';
import { smMenu } from '../../components/smsidebar';
import { SaleSteps, StepFooter } from '../../components/salewizard';
import { lineSellable, productSellable, volumeSellable } from '../../lib/saleRules';
import { PAYMENT_METHODS, isLoyalPhone, shopToday, type PaymentMethod } from '../../lib/orderPayment';

interface Line {
  key: string;
  product_id: string;
  name: string;
  quantity: string;
  price: string;
  volume?: number;
  variant?: string;
  variantLabel?: string;
}

/**
 * New Sale — the mobile twin of sales/create + POST /stock-manager/sales.
 * Products, picked bottlings (volume/variety with availability), retail
 * discounts / wholesale prices, customer and split payments all mirror the
 * website checkout; the server re-validates everything (stock, variety
 * buckets, payment totals) and answers 422 with the website's messages.
 *
 * Known scope note: empty-bottle sale lines are not offered here yet (the
 * website supports them); they remain a website-only action.
 */
export default function SmSaleNew() {
  const { data, error, loading, reload } = useAsyncData(() => fetchSaleOptions(), []);

  const [saleType, setSaleType] = useState<'retail' | 'wholesale'>('retail');
  const [lines, setLines] = useState<Line[]>([]);
  const [productSearch, setProductSearch] = useState('');

  const [pickedProductId, setPickedProductId] = useState('');
  const [pickedVolume, setPickedVolume] = useState<number | undefined>(undefined);
  const [pickedVariant, setPickedVariant] = useState<string | undefined>(undefined);
  const [lineQty, setLineQty] = useState('');
  const [linePrice, setLinePrice] = useState('');

  const [customerName, setCustomerName] = useState('');
  const [customerPhone, setCustomerPhone] = useState('');
  const [createBill, setCreateBill] = useState(false);
  const [partialPayment, setPartialPayment] = useState(false);
  const [initialPayment, setInitialPayment] = useState('');
  const [paymentMode, setPaymentMode] = useState<'single' | 'multi'>('single');
  const [method, setMethod] = useState<PaymentMethod>('cash');
  const [splitAmounts, setSplitAmounts] = useState<Partial<Record<PaymentMethod, string>>>({});
  const [saleDate, setSaleDate] = useState(shopToday());
  const [todayDate] = useState(shopToday());
  const [delayReason, setDelayReason] = useState('');

  const [busy, setBusy] = useState(false);
  const [submitError, setSubmitError] = useState<string | null>(null);

  // Which step of the sale flow is on screen: 0 type, 1 customer, 2 products, 3 payment.
  const [step, setStep] = useState(0);
  const scrollRef = useRef<ScrollView>(null);

  const buckets = useMemo<SmVarietyBuckets>(() => data?.productVarieties ?? {}, [data]);
  const products = useMemo(() => data?.products ?? [], [data]);

  // Retail never offers oil fragrance below 50ml and wholesale never offers
  // brand perfumes, so the picker only lists what this sale type sells.
  const saleProducts = useMemo(
    () =>
      products.filter((p) =>
        productSellable(
          p.product?.category,
          (buckets[String(p.product_id)] ?? []).map((b) => b.volume),
          saleType,
        ),
      ),
    [products, buckets, saleType],
  );

  const filtered = useMemo(() => {
    const q = productSearch.trim().toLowerCase();
    const list = saleProducts.filter((p) => (p.quantity ?? 0) > 0);
    if (!q) return list;
    return list.filter(
      (p) => (p.product?.name ?? '').toLowerCase().includes(q) || (p.product?.brand ?? '').toLowerCase().includes(q),
    );
  }, [saleProducts, productSearch]);

  const pickedProduct = products.find((p) => String(p.product_id) === pickedProductId) ?? null;
  // Only the sizes this sale type sells: retail hides 6ml, 12ml and 30ml.
  const pickedBuckets = pickedProductId
    ? (buckets[pickedProductId] ?? []).filter((b) =>
        volumeSellable(pickedProduct?.product?.category, b.volume, saleType),
      )
    : [];
  const pickedBucket = pickedBuckets.find((b) => b.volume === pickedVolume) ?? null;
  const pickedVariantRow = pickedBucket?.variants.find((v) => v.key === pickedVariant) ?? null;

  const addLine = () => {
    if (!pickedProductId || !lineQty) return;
    if (pickedBuckets.length > 0 && (!pickedVolume || !pickedVariant)) return;
    setLines((prev) => [
      ...prev,
      {
        key: `${pickedProductId}-${pickedVolume ?? 0}-${pickedVariant ?? 'x'}-${prev.length}`,
        product_id: pickedProductId,
        name: pickedProduct?.product?.name ?? `Product #${pickedProductId}`,
        quantity: lineQty,
        price: linePrice,
        volume: pickedBuckets.length > 0 ? pickedVolume : undefined,
        variant: pickedBuckets.length > 0 ? pickedVariant : undefined,
        variantLabel: pickedVariantRow?.label,
      },
    ]);
    setPickedProductId('');
    setPickedVolume(undefined);
    setPickedVariant(undefined);
    setLineQty('');
    setLinePrice('');
  };

  const subtotal = lines.reduce((sum, l) => {
    const price =
      Number(l.price || 0) ||
      (l.variant
        ? (buckets[l.product_id]?.find((b) => b.volume === l.volume)?.variants.find((v) => v.key === l.variant)?.price ??
          products.find((p) => String(p.product_id) === l.product_id)?.selling_price ??
          0)
        : products.find((p) => String(p.product_id) === l.product_id)?.selling_price ??
          0);
    return sum + Number(l.quantity || 0) * price;
  }, 0);

  const payments: NonNullable<SmSaleFields['payments']> =
    paymentMode === 'multi'
      ? PAYMENT_METHODS.map((m) => ({
          method: m.key,
          amount: Number(splitAmounts[m.key] || 0),
        })).filter((p) => p.amount > 0)
      : [{ method }];

  // Loyal Customers only: partial payment or a credit bill. The server checks again.
  const isLoyal = isLoyalPhone(customerPhone, data?.loyalCustomers);
  const initialNumber = parseFloat(initialPayment || '0') || 0;
  const paymentTarget = partialPayment ? initialNumber : subtotal;
  const partialInvalid = partialPayment && (initialNumber <= 0.005 || initialNumber >= subtotal - 0.005);
  const paymentTotal = payments.reduce((sum, p) => sum + Number(p.amount ?? (paymentMode === 'single' ? paymentTarget : 0)), 0);

  const canSubmit =
    lines.length > 0 &&
    (createBill
      ? isLoyal && customerPhone.trim().length > 0
      : partialPayment
        ? isLoyal && !partialInvalid && payments.length > 0 && (paymentMode === 'single' || Math.abs(paymentTotal - initialNumber) < 0.01)
        : payments.length > 0 && (paymentMode === 'single' || Math.abs(paymentTotal - subtotal) < 0.01)) &&
    (saleDate.trim() === todayDate || delayReason.trim().length > 0);

  // Forward moves are one step at a time; going back is always free.
  const goToStep = (next: number) => {
    const target = Math.max(0, Math.min(3, next));
    if (target > step + 1) return;
    // Payment only opens once something is actually being sold.
    if (target === 3 && lines.length === 0) return;
    setStep(target);
    scrollRef.current?.scrollTo({ y: 0, animated: true });
  };

  // Walk-in: clear anything typed on the customer step and move on.
  const skipCustomer = () => {
    setCustomerName('');
    setCustomerPhone('');
    setStep(2);
    scrollRef.current?.scrollTo({ y: 0, animated: true });
  };

  // Switching sale type can strand lines the new type does not sell — drop
  // them, and the picked product too, instead of submitting them.
  const pickSaleType = (next: 'retail' | 'wholesale') => {
    setSaleType(next);
    setLines((prev) =>
      prev.filter((line) =>
        lineSellable(
          products.find((p) => String(p.product_id) === line.product_id)?.product?.category,
          line.volume,
          next,
        ),
      ),
    );
    if (!productSellable(pickedProduct?.product?.category, pickedBuckets.map((b) => b.volume), next)) {
      setPickedProductId('');
      setPickedVolume(undefined);
      setPickedVariant(undefined);
    }
  };

  const submit = async () => {
    if (busy || !canSubmit) return;
    setBusy(true);
    setSubmitError(null);
    try {
      const fields: SmSaleFields = {
        customer_name: customerName || undefined,
        customer_phone: customerPhone || undefined,
        sale_date: saleDate.trim() || undefined,
        delay_reason: saleDate.trim() !== todayDate ? (delayReason.trim() || undefined) : undefined,
        ...(createBill
          ? { create_bill: true }
          : { ...(partialPayment ? { partial_payment: true, initial_payment: initialNumber } : {}), payment_mode: paymentMode, payments }),
        sale_type: saleType,
        items: lines.map((l) => ({
          product_id: l.product_id,
          quantity: Number(l.quantity),
          custom_price: saleType === 'wholesale' && l.price ? Number(l.price) : undefined,
          discount_price: saleType === 'retail' && l.price ? Number(l.price) : undefined,
          volume: l.volume ?? null,
          variant: l.variant ?? null,
        })),
      };
      await createSale(fields);
      router.back();
    } catch (e) {
      setSubmitError(messageOf(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <AdminPage scrollRef={scrollRef} title="New Sale" eyebrow="Stock Manager" onMenu={smMenu.open} accent={SM_ACCENT.main} onBack={() => router.back()}>
      {error ? <Banner kind="error" message={error} /> : null}
      {submitError ? <Banner kind="error" message={submitError} /> : null}

      {loading ? (
        <LoadingView label="Loading sale form…" />
      ) : error && !data ? (
        <ErrorView message={error} onRetry={reload} />
      ) : (
        <>
          <SaleSteps step={step} accent={SM_ACCENT.main} onGo={goToStep} />

          {step === 0 ? (
            <>
              <GroupLabel>Sale type</GroupLabel>
              <ChipRow>
                <Chip label="Retail" active={saleType === 'retail'} onPress={() => pickSaleType('retail')} />
                <Chip label="Wholesale" active={saleType === 'wholesale'} onPress={() => pickSaleType('wholesale')} />
              </ChipRow>
              <StepFooter continueLabel="Customer" onContinue={() => goToStep(1)} />
            </>
          ) : null}

          {step === 1 ? (
            <>
              <GroupLabel>Customer (optional)</GroupLabel>
              <AuthField label="Name" value={customerName} onChangeText={setCustomerName} placeholder="Walk-in customer" icon="person-outline" />
              <AuthField label="Phone" value={customerPhone} onChangeText={setCustomerPhone} placeholder="07…" icon="call-outline" keyboardType="phone-pad" />
              <StepFooter
                continueLabel="Products"
                onBack={() => goToStep(0)}
                onSkip={skipCustomer}
                skipLabel="Skip — walk-in"
                onContinue={() => goToStep(2)}
              />
            </>
          ) : null}

          {step === 2 ? (
            <>
              <GroupLabel>Add product</GroupLabel>
          <AuthField label="Search" value={productSearch} onChangeText={setProductSearch} placeholder="Product or brand…" icon="search-outline" />
          <ChipRow>
            {filtered.slice(0, 30).map((p) => (
              <Chip
                key={String(p.product_id)}
                label={`${p.product?.name ?? 'Product'} (${p.quantity})`}
                active={pickedProductId === String(p.product_id)}
                onPress={() => {
                  setPickedProductId(String(p.product_id));
                  setPickedVolume(undefined);
                  setPickedVariant(undefined);
                }}
              />
            ))}
          </ChipRow>
          {filtered.length === 0 ? <EmptyView icon="cube-outline" title="No products in stock" hint="Stock in first." /> : null}

          {pickedBuckets.length > 0 ? (
            <>
              <Text style={styles.label}>Bottle volume (this product is bottled)</Text>
              <ChipRow>
                {pickedBuckets.map((b) => (
                  <Chip
                    key={b.volume}
                    label={b.label}
                    active={pickedVolume === b.volume}
                    onPress={() => {
                      setPickedVolume(b.volume);
                      setPickedVariant(undefined);
                    }}
                  />
                ))}
              </ChipRow>
              {pickedBucket ? (
                <>
                  <Text style={styles.label}>Variety</Text>
                  <ChipRow>
                    {pickedBucket.variants.map((v) => (
                      <Chip
                        key={v.key}
                        label={`${v.label} (${v.available})`}
                        active={pickedVariant === v.key}
                        onPress={() => setPickedVariant(v.key)}
                      />
                    ))}
                  </ChipRow>
                </>
              ) : null}
            </>
          ) : null}

          <View style={styles.lineRow}>
            <View style={{ flex: 1 }}>
              <AuthField
                label="Quantity"
                value={lineQty}
                onChangeText={setLineQty}
                placeholder="1"
                icon="layers-outline"
                keyboardType="number-pad"
              />
            </View>
            <View style={{ flex: 1 }}>
              <AuthField
                label={saleType === 'retail' ? 'Discount price' : 'Custom price'}
                value={linePrice}
                onChangeText={setLinePrice}
                placeholder="default"
                icon="cash-outline"
                keyboardType="numeric"
              />
            </View>
          </View>
          <Pressable
            onPress={addLine}
            style={({ pressed }) => [styles.addBtn, pressed && styles.pressed, (!pickedProductId || !lineQty) && styles.disabled]}
            disabled={!pickedProductId || !lineQty}
            accessibilityRole="button"
          >
            <Text style={styles.addBtnText}>Add to sale</Text>
          </Pressable>

          {lines.length > 0 ? (
            <>
              <GroupLabel>Sale items</GroupLabel>
              {lines.map((l, i) => (
                <View key={l.key} style={styles.cartLine}>
                  <View style={{ flex: 1 }}>
                    <Text style={styles.cartName}>
                      {l.name} × {l.quantity}
                    </Text>
                    <Text style={styles.cartMeta}>
                      {l.variantLabel ? `${l.volume}ml · ${l.variantLabel}` : 'Standard line'}
                      {l.price ? ` · price ${l.price}` : ''}
                    </Text>
                  </View>
                  <Pressable
                    onPress={() => setLines((prev) => prev.filter((_, j) => j !== i))}
                    hitSlop={8}
                    accessibilityLabel="Remove line"
                  >
                    <Text style={styles.remove}>Remove</Text>
                  </Pressable>
                </View>
              ))}
            </>
          ) : null}

              <StepFooter
                continueLabel="Payment"
                onBack={() => goToStep(1)}
                continueDisabled={lines.length === 0}
                onContinue={() => goToStep(3)}
              />
            </>
          ) : null}

          {step === 3 ? (
            <>
              <GroupLabel>Payment</GroupLabel>
              <GroupLabel>Sale date</GroupLabel>
              <AuthField
                label="Sale date (YYYY-MM-DD)"
                value={saleDate}
                onChangeText={setSaleDate}
                placeholder={todayDate}
                icon="calendar-outline"
              />
              <Text style={{ color: COLORS.textMuted, fontSize: 12, marginBottom: 8 }}>
                Today is {todayDate}. Enter an earlier date to record a sale for that day; then give the reason for the delay.
              </Text>
              {saleDate.trim() !== todayDate ? (
                <AuthField
                  label="Reason for delay (required)"
                  value={delayReason}
                  onChangeText={setDelayReason}
                  placeholder="Why was this sale recorded late?"
                  icon="document-text-outline"
                />
              ) : null}
          <ChipRow>
            <Chip
              label="Pay now"
              active={!createBill && !partialPayment}
              onPress={() => { setCreateBill(false); setPartialPayment(false); }}
            />
            {isLoyal ? (
              <>
                <Chip
                  label="Partial payment"
                  active={partialPayment}
                  onPress={() => { setCreateBill(false); setPartialPayment(true); }}
                />
                <Chip
                  label="Create bill"
                  active={createBill}
                  onPress={() => { setPartialPayment(false); setCreateBill(true); }}
                />
              </>
            ) : null}
          </ChipRow>
          {!isLoyal ? (
            <Text style={{ color: COLORS.textMuted, fontSize: 12, marginBottom: 8 }}>
              Partial payment and Create Bill are only for Loyal Customers. Enter the phone of a Loyal Customer on the Customer step.
            </Text>
          ) : null}
          {createBill ? (
            <>
              <Text style={{ color: COLORS.textMuted, fontSize: 12, marginBottom: 8 }}>
                Credit bill — no payment is collected now. Only a Loyal Customer can be billed; enter their name and phone on the Customer step.
              </Text>
              {!customerPhone.trim() ? (
                <Banner kind="error" message="Enter the Loyal Customer's phone on the Customer step to create a bill." />
              ) : null}
            </>
          ) : (
            <>
          {partialPayment ? (
            <>
              <AuthField
                label="Amount paying now (TZS)"
                value={initialPayment}
                onChangeText={setInitialPayment}
                placeholder="0"
                icon="cash-outline"
                keyboardType="numeric"
              />
              <Banner
                kind={partialInvalid ? 'error' : 'success'}
                message={
                  partialInvalid
                    ? `Enter an amount above zero and below ${formatMoney(subtotal)}.`
                    : `Paying now ${formatMoney(initialNumber)} · Balance later ${formatMoney(Math.max(0, subtotal - initialNumber))}`
                }
              />
            </>
          ) : null}
          <ChipRow>
            <Chip label="Single payment" active={paymentMode === 'single'} onPress={() => setPaymentMode('single')} />
            <Chip label="Split payments" active={paymentMode === 'multi'} onPress={() => setPaymentMode('multi')} />
          </ChipRow>
          {paymentMode === 'single' ? (
            <ChipRow>
              {PAYMENT_METHODS.map((m) => (
                <Chip key={m.key} label={m.label} active={method === m.key} onPress={() => setMethod(m.key)} />
              ))}
            </ChipRow>
          ) : (
            <>
              {PAYMENT_METHODS.map((m) => (
                <AuthField
                  key={m.key}
                  label={`${m.label} amount`}
                  value={splitAmounts[m.key] ?? ''}
                  onChangeText={(v) => setSplitAmounts((prev) => ({ ...prev, [m.key]: v }))}
                  placeholder="0"
                  icon={m.key === 'cash' ? 'cash-outline' : m.key === 'crdb' || m.key === 'nmb' ? 'business-outline' : 'phone-portrait-outline'}
                  keyboardType="numeric"
                />
              ))}
              {paymentMode === 'multi' && Math.abs(paymentTotal - paymentTarget) >= 0.01 && lines.length > 0 ? (
                <Banner
                  kind="error"
                  message={`Payment breakdown (${formatMoney(paymentTotal)}) must equal the ${partialPayment ? 'amount paying now' : 'sale total'} (${formatMoney(paymentTarget)}).`}
                />
              ) : null}
            </>
          )}
            </>
          )}

          <StatGrid>
            <StatTile label="Lines" value={lines.length} />
            <StatTile label="Total" value={formatMoney(subtotal)} tone="success" />
          </StatGrid>

              <Pressable
                onPress={submit}
                style={({ pressed }) => [styles.submitBtn, pressed && styles.pressed, !canSubmit && styles.disabled]}
                disabled={!canSubmit}
                accessibilityRole="button"
              >
                <Text style={styles.submitText}>
                  {createBill ? 'Create bill' : partialPayment ? `Partial payment · ${formatMoney(initialNumber)}` : 'Complete sale'}
                </Text>
              </Pressable>
              <StepFooter onBack={() => goToStep(2)} />
            </>
          ) : null}
        </>
      )}

      <BusyOverlay visible={busy} label="Recording sale…" />
    </AdminPage>
  );
}

function formatMoney(value: number): string {
  return new Intl.NumberFormat('en-US', { maximumFractionDigits: 0 }).format(Math.round(value || 0));
}

const styles = StyleSheet.create({
  label: { color: COLORS.textSecondary, fontSize: 12.5, fontWeight: '700', marginTop: 6 },
  lineRow: { flexDirection: 'row', gap: 10 },
  addBtn: {
    backgroundColor: SM_ACCENT.soft,
    borderWidth: 1,
    borderColor: SM_ACCENT.border,
    borderRadius: RADIUS.md,
    alignItems: 'center',
    paddingVertical: 11,
  },
  addBtnText: { color: SM_ACCENT.light, fontWeight: '800', fontSize: 14 },
  disabled: { opacity: 0.4 },
  pressed: { opacity: 0.7 },
  cartLine: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    backgroundColor: COLORS.surface,
    borderWidth: 1,
    borderColor: COLORS.border,
    borderRadius: RADIUS.md,
    padding: 12,
  },
  cartName: { color: COLORS.text, fontSize: 14, fontWeight: '700' },
  cartMeta: { color: COLORS.textMuted, fontSize: 12, marginTop: 2 },
  remove: { color: COLORS.danger, fontSize: 12.5, fontWeight: '700' },
  submitBtn: {
    backgroundColor: BUTTON.fill,
    borderRadius: RADIUS.md,
    alignItems: 'center',
    paddingVertical: 15,
    marginTop: 6,
  },
  submitText: { color: BUTTON.text, fontSize: 15.5, fontWeight: '800' },
});
