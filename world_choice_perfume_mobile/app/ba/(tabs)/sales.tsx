import { router } from 'expo-router';
import { useState } from 'react';
import { Pressable, StyleSheet, Text } from 'react-native';
import { Banner } from '../../../components/authkit';
import { baMenu } from '../../../components/basidebar';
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
import { fetchBaSales } from '../../../lib/baApi';
import { formatDateTime, formatMoney } from '../../../lib/format';
import { staffSession } from '../../../lib/staffSession';
import { BA_ACCENT } from '../../../lib/theme';

/**
 * Sales — the website's branch-admin/sales index: the branch's latest 50
 * sales with the same filters the Blade page offers (a cashier chip row and
 * a date range), the window total, and the approved cashiers you can filter
 * by. Tap opens the receipt; the header button starts a new sale.
 */
export default function BaSales() {
  const [cashierId, setCashierId] = useState('');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [statusFilter, setStatusFilter] = useState<PaymentStatusFilter>('all');

  const { data, error, loading, sessionExpired, reload } = useAsyncData(
    () =>
      fetchBaSales({
        cashier_id: cashierId || undefined,
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
        payment_status: statusFilter === 'all' ? undefined : statusFilter,
      }),
    [cashierId, dateFrom, dateTo, statusFilter],
  );
  const [refreshing, setRefreshing] = useState(false);

  if (sessionExpired) {
    staffSession.clear();
    router.replace('/staff');
    return null;
  }

  const hasFilters = Boolean(cashierId || dateFrom || dateTo || statusFilter !== 'all');

  return (
    <AdminPage
      title="Sales"
      eyebrow="Branch Admin"
      accent={BA_ACCENT.main}
      onMenu={baMenu.open}
      refreshing={refreshing}
      onRefresh={async () => {
        setRefreshing(true);
        await reload();
        setRefreshing(false);
      }}
      action={
        <Pressable
          onPress={() => router.push('/ba/sale-new')}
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
        <Chip label="All cashiers" active={!cashierId} onPress={() => setCashierId('')} />
        {(data?.cashiers ?? []).map((c) => (
          <Chip
            key={String(c.id)}
            label={c.name}
            active={cashierId === String(c.id)}
            onPress={() => setCashierId(cashierId === String(c.id) ? '' : String(c.id))}
          />
        ))}
      </ChipRow>

      <ChipRow>
        <Chip label="Today" active={!dateFrom && !dateTo} onPress={() => { setDateFrom(''); setDateTo(''); }} />
        <Chip
          label="This week"
          active={dateFrom === weekAgo() && !dateTo}
          onPress={() => { setDateFrom(weekAgo()); setDateTo(''); }}
        />
        <Chip
          label="This month"
          active={dateFrom === monthAgo() && !dateTo}
          onPress={() => { setDateFrom(monthAgo()); setDateTo(''); }}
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
          icon="cart-outline"
          title={hasFilters ? 'No sales match these filters' : 'No sales yet'}
          hint={hasFilters ? 'Widen the dates or clear the cashier filter.' : 'Ring up the first sale from the New button above.'}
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
                  sale.cashier?.name ? `Cashier: ${sale.cashier.name}` : null,
                  sale.payment_summary ?? null,
                ].filter(Boolean) as string[]}
                onPress={() => router.push({ pathname: '/ba/sale-detail', params: { id: String(sale.id) } })}
              >
                <InvoiceButton rolePrefix="ba" kind="sales" id={sale.id} />
                {balance > 0.005 ? (
                  <InvoicePayButton
                    balance={balance}
                    accent={BA_ACCENT.main}
                    onPress={() => router.push({ pathname: '/ba/sale-pay', params: { id: String(sale.id) } })}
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

function weekAgo() {
  return isoDay(-7);
}

function monthAgo() {
  return isoDay(-30);
}

const styles = StyleSheet.create({
  newBtn: {
    backgroundColor: BA_ACCENT.soft,
    borderColor: BA_ACCENT.border,
    borderWidth: 1,
    borderRadius: 999,
    paddingHorizontal: 12,
    paddingVertical: 6,
  },
  newBtnText: { color: BA_ACCENT.light, fontWeight: '800', fontSize: 12 },
});
