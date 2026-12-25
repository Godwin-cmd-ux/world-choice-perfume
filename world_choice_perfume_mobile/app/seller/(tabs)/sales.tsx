import { router } from 'expo-router';
import { useState } from 'react';
import { Pressable, StyleSheet, Text } from 'react-native';
import { Banner } from '../../../components/authkit';
import { AdminPage, BusyOverlay, Chip, ChipRow, DataCard, GroupLabel, useAsyncData } from '../../../components/adminkit';
import { InvoiceButton } from '../../../components/InvoiceButton';
import { InvoicePayButton } from '../../../components/InvoicePayButton';
import { PaymentStatusKey } from '../../../components/PaymentStatusKey';
import { EmptyView, ErrorView, LoadingView } from '../../../components/ui';
import {
  PAYMENT_STATUS_FILTERS,
  normalisePaymentStatus,
  paymentStatusLabel,
  paymentStatusTint,
  type PaymentStatusFilter,
} from '../../../lib/paymentStatus';
import { fetchSellerSales } from '../../../lib/sellerApi';
import { formatDateTime, formatMoney } from '../../../lib/format';
import { staffSession } from '../../../lib/staffSession';
import { SELLER_ACCENT } from '../../../lib/theme';
import { sellerMenu } from '../../../components/sellersidebar';

/**
 * My Sales — the website's seller/sales index: the member's OWN sales
 * (cashier_id filter, server-side) with the same date range the Blade page
 * offers, the window total, and the receipt behind each row. Tap opens the
 * receipt; the header button starts a new sale.
 */
export default function SellerSales() {
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [statusFilter, setStatusFilter] = useState<PaymentStatusFilter>('all');

  const { data, error, loading, sessionExpired, reload } = useAsyncData(
    () =>
      fetchSellerSales({
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
        payment_status: statusFilter === 'all' ? undefined : statusFilter,
      }),
    [dateFrom, dateTo, statusFilter],
  );
  const [refreshing, setRefreshing] = useState(false);

  if (sessionExpired) {
    staffSession.clear();
    router.replace('/staff');
    return null;
  }

  const hasFilters = Boolean(dateFrom || dateTo || statusFilter !== 'all');

  return (
    <AdminPage
      onMenu={sellerMenu.open}
      title="My Sales"
      eyebrow="Seller"
      accent={SELLER_ACCENT.main}
      refreshing={refreshing}
      onRefresh={async () => {
        setRefreshing(true);
        await reload();
        setRefreshing(false);
      }}
      action={
        <Pressable
          onPress={() => router.push('/seller/sale-new')}
          style={({ pressed }) => [styles.newBtn, pressed && { opacity: 0.7 }]}
          accessibilityRole="button"
          accessibilityLabel="New sale"
        >
          <Text style={styles.newBtnText}>+ New</Text>
        </Pressable>
      }
    >
      {error ? <Banner kind="error" message={error} actionLabel="Retry" onAction={reload} /> : null}

      <ChipRow>
        <Chip label="All dates" active={!dateFrom && !dateTo} onPress={() => { setDateFrom(''); setDateTo(''); }} />
        <Chip
          label="Today"
          active={dateFrom === isoDay(0) && dateTo === isoDay(0)}
          onPress={() => { setDateFrom(isoDay(0)); setDateTo(isoDay(0)); }}
        />
        <Chip
          label="This week"
          active={dateFrom === isoDay(-7) && !dateTo}
          onPress={() => { setDateFrom(isoDay(-7)); setDateTo(''); }}
        />
        <Chip
          label="This month"
          active={dateFrom === isoDay(-30) && !dateTo}
          onPress={() => { setDateFrom(isoDay(-30)); setDateTo(''); }}
        />
      </ChipRow>

      <ChipRow>
        {PAYMENT_STATUS_FILTERS.map((f) => (
          <Chip key={f.key} label={f.label} active={statusFilter === f.key} onPress={() => setStatusFilter(f.key)} />
        ))}
      </ChipRow>

      {loading && !data ? (
        <LoadingView label="Loading sales…" />
      ) : error && !data ? (
        <ErrorView message={error} onRetry={reload} />
      ) : !data || data.sales.length === 0 ? (
        <EmptyView
          icon="receipt-outline"
          title={hasFilters ? 'No sales in this range' : 'No sales yet'}
          hint={hasFilters ? 'Widen the dates to see more.' : 'Ring up the first sale from the New button above.'}
        />
      ) : (
        <>
          <PaymentStatusKey />
          <GroupLabel>Latest first</GroupLabel>
          <DataCard
            title={hasFilters ? 'Filtered total' : 'Total'}
            subtitle={`${data.sales.length} sales`}
            badge={formatMoney(data.totalSales)}
            badgeTone="success"
          />
          {data.sales.map((sale) => {
            const statusKey = normalisePaymentStatus(sale.payment_status);
            const tint = paymentStatusTint(statusKey);
            const balance = Number(sale.balance ?? (statusKey === 'paid' ? 0 : sale.total ?? 0));
            return (
              <DataCard
                key={String(sale.id)}
                title={sale.sale_number ?? `Sale #${sale.id}`}
                subtitle={sale.customer?.name ?? 'Walk-in customer'}
                badge={paymentStatusLabel(sale.payment_status)}
                badgeTone={statusKey === 'paid' ? 'success' : statusKey === 'partially_paid' ? 'info' : 'warning'}
                tint={tint}
                lines={[
                  `${formatMoney(sale.total ?? 0)} · Paid ${formatMoney(sale.amount_paid ?? 0)} · Balance ${formatMoney(balance)}`,
                  formatDateTime(sale.created_at),
                  sale.payment_summary ?? null,
                ].filter(Boolean) as string[]}
                onPress={() => router.push({ pathname: '/seller/sale-detail', params: { id: String(sale.id) } })}
              >
                <InvoiceButton rolePrefix="seller" kind="sales" id={sale.id} />
                {balance > 0.005 ? (
                  <InvoicePayButton
                    balance={balance}
                    accent={SELLER_ACCENT.main}
                    onPress={() => router.push({ pathname: '/seller/sale-pay', params: { id: String(sale.id) } })}
                  />
                ) : null}
              </DataCard>
            );
          })}
        </>
      )}

      <BusyOverlay visible={refreshing} />
    </AdminPage>
  );
}

function isoDay(offsetDays: number): string {
  const d = new Date();
  d.setDate(d.getDate() + offsetDays);
  return d.toISOString().slice(0, 10);
}

const styles = StyleSheet.create({
  newBtn: {
    backgroundColor: SELLER_ACCENT.soft,
    borderColor: SELLER_ACCENT.border,
    borderWidth: 1,
    borderRadius: 999,
    paddingHorizontal: 12,
    paddingVertical: 6,
  },
  newBtnText: { color: SELLER_ACCENT.light, fontWeight: '800', fontSize: 12 },
});
