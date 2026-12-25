import { router } from 'expo-router';
import { useMemo, useRef, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { AuthField, Banner } from '../../components/authkit';
import { AdminPage, BusyOverlay, Chip, ChipRow, GroupLabel, useAsyncData } from '../../components/adminkit';
import { EmptyView, GoldButton, LoadingView, ErrorView } from '../../components/ui';
import { SaleSteps, StepFooter } from '../../components/salewizard';
import { createCashierSale, fetchCashierSaleOptions, type CashierEmptyBottleLine, type CashierSaleItemInput } from '../../lib/cashierApi';
import { formatMoney } from '../../lib/format';
import { PAYMENT_METHODS, isLoyalPhone, shopToday, type PaymentMethod } from '../../lib/orderPayment';
import { lineSellable, productSellable, volumeSellable } from '../../lib/saleRules';
import { CASHIER_ACCENT, COLORS, RADIUS } from '../../lib/theme';
import { cashierMenu } from '../../components/cashiersidebar';

interface Line {
  key: string;
  kind: 'product' | 'bottle';
  product_id?: string;
  name: string;
  quantity: string;
  price: string;
  volume?: number;
  variant?: string;
}

/**
 * New Sale — the mobile twin of cashier/sales/create + POST /api/cashier/sales.
 * Products, picked bottlings (volume/variety), a custom price (the cashier
 * store honours custom_price and records the website's Price Customized
 * audit), empty-bottle lines in wholesale mode, customer details and split
 * payments all mirror the website checkout; the server re-validates
 * everything and answers 422 with the website's messages. The screen is
 * read-only while monitoring another branch — the server answers 403 there.
 */
export default function CashierSaleNew() {
  const { data, error, loading, reload } = useAsyncData(() => fetchCashierSaleOptions(), []);

  const [saleType, setSaleType] = useState<'retail' | 'wholesale'>('retail');
  const [lines, setLines] = useState<Line[]>([]);
  const [productSearch, setProductSearch] = useState('');

  const [pickedProductId, setPickedProductId] = useState('');
  const [pickedVolume, setPickedVolume] = useState<number | undefined>(undefined);
  const [pickedVariant, setPickedVariant] = useState<string | undefined>(undefined);
  const [lineQty, setLineQty] = useState('');
  const [linePrice, setLinePrice] = useState('');

  const [bottleVolume, setBottleVolume] = useState('');
  const [bottleVariant, setBottleVariant] = useState('');
  const [bottleQty, setBottleQty] = useState('');
  const [bottlePrice, setBottlePrice] = useState('');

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

  const buckets = useMemo(() => data?.productVarieties ?? {}, [data]);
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
  const defaultPrice = pickedVariantRow?.price ?? pickedProduct?.selling_price ?? 0;

  const addLine = () => {
    if (!pickedProductId || !lineQty) return;
    if (pickedBuckets.length > 0 && (!pickedVolume || !pickedVariant)) return;
    setLines((prev) => [
      ...prev,
      {
        key: `${pickedProductId}-${pickedVolume ?? 0}-${pickedVariant ?? 'x'}-${prev.length}`,
        kind: 'product',
        product_id: pickedProductId,
        name: pickedProduct?.product?.name ?? `Product #${pickedProductId}`,
        quantity: lineQty,
        price: linePrice,
        volume: pickedBuckets.length > 0 ? pickedVolume : undefined,
        variant: pickedBuckets.length > 0 ? pickedVariant : undefined,
      },
    ]);
    setPickedProductId('');
    setPickedVolume(undefined);
    setPickedVariant(undefined);
    setLineQty('');
    setLinePrice('');
  };

  const addBottleLine = () => {
    if (!bottleVolume || !bottleQty || !bottlePrice) return;
    const variantMap = data?.bottleVariants[bottleVolume];
    if (variantMap && Object.keys(variantMap).length > 0 && !bottleVariant) return;
    setLines((prev) => [
      ...prev,
      {
        key: `bottle-${bottleVolume}-${bottleVariant || 'plain'}-${prev.length}`,
        kind: 'bottle',
        name: `Empty bottle ${bottleVolume}ml`,
        quantity: bottleQty,
        price: bottlePrice,
        volume: Number(bottleVolume),
        variant: variantMap && Object.keys(variantMap).length > 0 ? bottleVariant || undefined : undefined,
      },
    ]);
    setBottleVolume('');
    setBottleVariant('');
    setBottleQty('');
    setBottlePrice('');
  };

  const productLines = lines.filter((l) => l.kind === 'product');
  const bottleLines = lines.filter((l) => l.kind === 'bottle');
  const total = lines.reduce((sum, l) => sum + Number(l.quantity || 0) * Number(l.price || 0), 0);

  const paymentSum = PAYMENT_METHODS.reduce(
    (sum, m) => sum + Number(splitAmounts[m.key] || 0),
    0,
  );

  // Loyal Customers only: partial payment or a credit bill. The server checks again.
  const isLoyal = isLoyalPhone(customerPhone, data?.loyalCustomers);
  const initialNumber = parseFloat(initialPayment || '0') || 0;
  const partialInvalid = partialPayment && (initialNumber <= 0.005 || initialNumber >= total - 0.005);
  const paymentTarget = partialPayment ? initialNumber : total;

  const submit = async () => {
    setBusy(true);
    setSubmitError(null);
    try {
      const items: CashierSaleItemInput[] = productLines.map((l) => ({
        product_id: l.product_id!,
        quantity: Number(l.quantity),
        custom_price: l.price ? Number(l.price) : undefined,
        volume: l.volume,
        variant: l.variant,
      }));
      const emptyBottles: CashierEmptyBottleLine[] = bottleLines.map((l) => ({
        volume: l.volume!,
        quantity: Number(l.quantity),
        price: Number(l.price),
        variant: l.variant,
      }));

      const res = await createCashierSale({
        customer_name: customerName.trim() || undefined,
        customer_phone: customerPhone.trim() || undefined,
        sale_date: saleDate.trim() || undefined,
        delay_reason: saleDate.trim() !== todayDate ? (delayReason.trim() || undefined) : undefined,
        ...(createBill
          ? { create_bill: true }
          : {
              ...(partialPayment ? { partial_payment: true, initial_payment: initialNumber } : {}),
              payment_mode: paymentMode,
              payments:
                paymentMode === 'single'
                  ? [{ method }]
                  : PAYMENT_METHODS.map((m) => ({
                      method: m.key,
                      amount: Number(splitAmounts[m.key] || 0),
                    })).filter((p) => p.amount > 0),
            }),
        items,
        empty_bottles: emptyBottles.length ? emptyBottles : undefined,
        sale_type: saleType,
      });

      const id = (res.sale as { id?: number | string } | undefined)?.id;
      router.replace({ pathname: '/cashier/sale-detail', params: { id: String(id ?? ''), notice: res.message } });
    } catch (e) {
      const err = e as { message?: string };
      setSubmitError(err.message ?? 'The sale could not be completed.');
    } finally {
      setBusy(false);
    }
  };

  const canSubmit =
    productLines.length + bottleLines.length > 0 &&
    (createBill
      ? isLoyal && customerPhone.trim().length > 0
      : partialPayment
        ? isLoyal && !partialInvalid && (paymentMode === 'single' || Math.abs(paymentSum - initialNumber) <= 0.01)
        : paymentMode === 'single' || Math.abs(paymentSum - total) <= 0.01) &&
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
        line.kind === 'product'
          ? lineSellable(
              products.find((p) => String(p.product_id) === line.product_id)?.product?.category,
              line.volume,
              next,
            )
          : next === 'wholesale',
      ),
    );
    if (!productSellable(pickedProduct?.product?.category, pickedBuckets.map((b) => b.volume), next)) {
      setPickedProductId('');
      setPickedVolume(undefined);
      setPickedVariant(undefined);
    }
  };

  return (
    <AdminPage scrollRef={scrollRef} title="New Sale" eyebrow="Cashier" accent={CASHIER_ACCENT.main} onBack={() => router.back()} onMenu={cashierMenu.open}>
      {error ? <ErrorView message={error} onRetry={reload} /> : null}
      {loading && !data ? <LoadingView label="Loading stock…" /> : null}
      {submitError ? <Banner kind="error" message={submitError} /> : null}

      {data ? (
        <>
          <SaleSteps step={step} accent={CASHIER_ACCENT.main} onGo={goToStep} />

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

          {step === 2 ? (
            <>

          <GroupLabel>Products</GroupLabel>
          <AuthField
            label="Search products"
            value={productSearch}
            onChangeText={setProductSearch}
            placeholder="Name or brand…"
            icon="search-outline"
          />
          {filtered.length === 0 ? (
            <EmptyView icon="cube-outline" title="No products in stock" hint="Branch stock with quantity above zero only." />
          ) : (
            <View style={styles.picker}>
              {filtered.slice(0, 12).map((p) => {
                const active = String(p.product_id) === pickedProductId;
                return (
                  <Pressable
                    key={String(p.id)}
                    onPress={() => {
                      setPickedProductId(String(p.product_id));
                      setPickedVolume(undefined);
                      setPickedVariant(undefined);
                    }}
                    style={[styles.pickRow, active && styles.pickRowActive]}
                    accessibilityRole="button"
                  >
                    <Text style={[styles.pickName, active && { color: CASHIER_ACCENT.light }]} numberOfLines={1}>
                      {p.product?.name ?? `Product #${p.product_id}`}
                    </Text>
                    <Text style={styles.pickMeta}>
                      {p.quantity} left · {formatMoney(p.selling_price)}
                    </Text>
                  </Pressable>
                );
              })}
            </View>
          )}

          {pickedProductId && pickedBuckets.length > 0 ? (
            <>
              <GroupLabel>Bottling</GroupLabel>
              <ChipRow>
                {pickedBuckets.map((b) => (
                  <Chip key={b.volume} label={b.label} active={pickedVolume === b.volume} onPress={() => { setPickedVolume(b.volume); setPickedVariant(undefined); }} />
                ))}
              </ChipRow>
              {pickedBucket ? (
                <ChipRow>
                  {pickedBucket.variants
                    .filter((v) => v.available > 0 || v.key === pickedVariant)
                    .map((v) => (
                      <Chip
                        key={v.key}
                        label={`${v.label} (${v.available})`}
                        active={pickedVariant === v.key}
                        onPress={() => setPickedVariant(v.key)}
                      />
                    ))}
                </ChipRow>
              ) : null}
            </>
          ) : null}

          {pickedProductId ? (
            <View style={styles.lineForm}>
              <View style={{ flex: 1 }}>
                <AuthField label="Quantity" value={lineQty} onChangeText={setLineQty} placeholder="1" icon="albums-outline" keyboardType="number-pad" />
              </View>
              <View style={{ flex: 1 }}>
                <AuthField
                  label={saleType === 'wholesale' ? 'Custom price' : 'Price (optional)'}
                  value={linePrice}
                  onChangeText={setLinePrice}
                  placeholder={formatMoney(defaultPrice)}
                  icon="pricetag-outline"
                  keyboardType="numeric"
                />
              </View>
            </View>
          ) : null}

          <GoldButton label="Add to sale" icon="add-outline" disabled={!pickedProductId || !lineQty || (pickedBuckets.length > 0 && (!pickedVolume || !pickedVariant))} onPress={addLine} />

          {saleType === 'wholesale' ? (
            <>
              <GroupLabel>Empty bottles (wholesale)</GroupLabel>
              <ChipRow>
                {Object.keys(data.bottleStock).map((vol) => (
                  <Chip key={vol} label={`${vol}ml (${data.bottleStock[vol]})`} active={bottleVolume === vol} onPress={() => { setBottleVolume(vol); setBottleVariant(''); }} />
                ))}
              </ChipRow>
              {bottleVolume && data.bottleVariants[bottleVolume] && Object.keys(data.bottleVariants[bottleVolume]).length > 0 ? (
                <ChipRow>
                  {Object.keys(data.bottleVariants[bottleVolume]).map((vk) => (
                    <Chip key={vk} label={`${vk} (${data.bottleVariants[bottleVolume][vk]})`} active={bottleVariant === vk} onPress={() => setBottleVariant(vk)} />
                  ))}
                </ChipRow>
              ) : null}
              <View style={styles.lineForm}>
                <View style={{ flex: 1 }}>
                  <AuthField label="Qty" value={bottleQty} onChangeText={setBottleQty} placeholder="1" icon="albums-outline" keyboardType="number-pad" />
                </View>
                <View style={{ flex: 1 }}>
                  <AuthField label="Price each" value={bottlePrice} onChangeText={setBottlePrice} placeholder="0" icon="pricetag-outline" keyboardType="numeric" />
                </View>
              </View>
              <GoldButton label="Add bottle line" icon="add-outline" disabled={!bottleVolume || !bottleQty || !bottlePrice} onPress={addBottleLine} />
            </>
          ) : null}

          <GroupLabel right={<Text style={styles.total}>{formatMoney(total)}</Text>}>Sale ({lines.length} lines)</GroupLabel>
          {lines.length === 0 ? (
            <EmptyView icon="cart-outline" title="Nothing added yet" hint="Pick a product and tap Add to sale." />
          ) : (
            lines.map((l) => (
              <View key={l.key} style={styles.cartRow}>
                <View style={{ flex: 1 }}>
                  <Text style={styles.cartName} numberOfLines={1}>
                    {l.quantity}× {l.name}
                    {l.volume ? ` · ${l.volume}ml` : ''}
                    {l.variant ? ` · ${l.variant}` : ''}
                  </Text>
                  <Text style={styles.cartMeta}>{l.price ? `${formatMoney(Number(l.price))} each` : 'branch price'}</Text>
                </View>
                <Pressable onPress={() => setLines((prev) => prev.filter((x) => x.key !== l.key))} hitSlop={8} accessibilityLabel="Remove line">
                  <Text style={styles.remove}>Remove</Text>
                </Pressable>
              </View>
            ))
          )}

              <StepFooter
                continueLabel="Payment"
                onBack={() => goToStep(1)}
                continueDisabled={lines.length === 0}
                onContinue={() => goToStep(3)}
              />
            </>
          ) : null}

          {step === 1 ? (
            <>
              <GroupLabel>Customer</GroupLabel>
              <AuthField label="Name (optional)" value={customerName} onChangeText={setCustomerName} placeholder="Walk-in by default" icon="person-outline" autoCapitalize="words" />
              <AuthField label="Phone (optional)" value={customerPhone} onChangeText={setCustomerPhone} placeholder="07…" icon="call-outline" keyboardType="phone-pad" />
              <StepFooter
                continueLabel="Products"
                onBack={() => goToStep(0)}
                onSkip={skipCustomer}
                skipLabel="Skip — walk-in"
                onContinue={() => goToStep(2)}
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
                    ? `Enter an amount above zero and below ${formatMoney(total)}.`
                    : `Paying now ${formatMoney(initialNumber)} · Balance later ${formatMoney(Math.max(0, total - initialNumber))}`
                }
              />
            </>
          ) : null}
          <ChipRow>
            <Chip label="Single" active={paymentMode === 'single'} onPress={() => setPaymentMode('single')} />
            <Chip label="Split" active={paymentMode === 'multi'} onPress={() => setPaymentMode('multi')} />
            {paymentMode === 'single' ? (
              <>
                {PAYMENT_METHODS.map((m) => (
                  <Chip key={m.key} label={m.label} active={method === m.key} onPress={() => setMethod(m.key)} />
                ))}
              </>
            ) : null}
          </ChipRow>
          {paymentMode === 'multi' ? (
            <>
              {PAYMENT_METHODS.map((m) => (
                <AuthField
                  key={m.key}
                  label={m.label}
                  value={splitAmounts[m.key] ?? ''}
                  onChangeText={(v) => setSplitAmounts((prev) => ({ ...prev, [m.key]: v }))}
                  placeholder="0"
                  icon={m.key === 'cash' ? 'cash-outline' : m.key === 'crdb' || m.key === 'nmb' ? 'business-outline' : 'phone-portrait-outline'}
                  keyboardType="numeric"
                />
              ))}
              <Banner
                kind={Math.abs(paymentSum - paymentTarget) <= 0.01 ? 'success' : 'error'}
                message={`Split ${formatMoney(paymentSum)} of ${formatMoney(paymentTarget)}${partialPayment ? ' paying now' : ''}`}
              />
            </>
          ) : null}
            </>
          )}

              <GoldButton
                label={busy ? 'Completing…' : createBill ? `Create bill · ${formatMoney(total)}` : partialPayment ? `Partial payment · ${formatMoney(initialNumber)}` : `Complete sale · ${formatMoney(total)}`}
                icon={createBill ? 'document-text-outline' : 'checkmark-circle-outline'}
                loading={busy}
                disabled={!canSubmit}
                onPress={submit}
                style={{ marginTop: 14 }}
              />
              <StepFooter onBack={() => goToStep(2)} />
            </>
          ) : null}
        </>
      ) : null}

      <BusyOverlay visible={busy} label="Completing sale…" />
    </AdminPage>
  );
}

const styles = StyleSheet.create({
  picker: {
    backgroundColor: COLORS.bgRaised,
    borderColor: COLORS.border,
    borderWidth: 1,
    borderRadius: RADIUS.md,
    maxHeight: 240,
    overflow: 'hidden',
  },
  pickRow: { paddingHorizontal: 12, paddingVertical: 10, borderBottomWidth: 1, borderBottomColor: COLORS.border },
  pickRowActive: { backgroundColor: CASHIER_ACCENT.soft },
  pickName: { color: COLORS.textSecondary, fontWeight: '700', fontSize: 13 },
  pickMeta: { color: COLORS.textMuted, fontSize: 11, marginTop: 2 },
  lineForm: { flexDirection: 'row', gap: 10 },
  total: { color: CASHIER_ACCENT.light, fontWeight: '800', fontSize: 13 },
  cartRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    backgroundColor: COLORS.bgRaised,
    borderColor: CASHIER_ACCENT.border,
    borderWidth: 1,
    borderRadius: RADIUS.md,
    padding: 12,
    marginBottom: 8,
  },
  cartName: { color: COLORS.textSecondary, fontWeight: '700', fontSize: 13 },
  cartMeta: { color: COLORS.textMuted, fontSize: 11, marginTop: 2 },
  remove: { color: COLORS.danger, fontWeight: '700', fontSize: 12 },
});
