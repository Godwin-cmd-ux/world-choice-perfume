import { router, useLocalSearchParams } from 'expo-router';
import { useSyncExternalStore, useState } from 'react';
import { View } from 'react-native';
import { Banner } from '../../components/authkit';
import { AdminPage, BusyOverlay, DataCard, GroupLabel, KV, useAsyncData } from '../../components/adminkit';
import { InvoiceButton } from '../../components/InvoiceButton';
import { InvoicePayButton } from '../../components/InvoicePayButton';
import { ErrorView, LoadingView } from '../../components/ui';
import { fetchCashierSale } from '../../lib/cashierApi';
import { cashierMonitor } from '../../lib/cashierMonitor';
import { formatDateTime, formatMoney } from '../../lib/format';
import { paymentStatusLabel } from '../../lib/paymentStatus';
import { staffSession } from '../../lib/staffSession';
import { CASHIER_ACCENT } from '../../lib/theme';
import { cashierMenu } from '../../components/cashiersidebar';

/**
 * Sale receipt — the website's cashier/sales/{id}: line items with their
 * product names, the payment summary and the branch. Personal server-side:
 * a sale rung up by anyone else answers 403 (the website's own rule).
 */
export default function CashierSaleDetail() {
  const { id, notice } = useLocalSearchParams<{ id: string; notice?: string }>();
  const { data, error, loading, sessionExpired, reload } = useAsyncData(() => fetchCashierSale(id!), [id]);
  const [refreshing, setRefreshing] = useState(false);
  const monitor = useSyncExternalStore(cashierMonitor.subscribe, cashierMonitor.get, cashierMonitor.get);

  if (sessionExpired) {
    staffSession.clear();
    router.replace('/staff');
    return null;
  }

  const sale = data?.sale;
  const due = sale ? Number(sale.balance ?? (sale.payment_status === 'paid' ? 0 : sale.total ?? 0)) : 0;
  const items = (sale?.items ?? []) as {
    id?: number | string;
    quantity?: number;
    unit_price?: number;
    total?: number;
    volume?: number | null;
    variant?: string | null;
    product?: { name?: string; brand?: string } | null;
    name?: string;
  }[];

  return (
    <AdminPage
      onMenu={cashierMenu.open}
      title={sale?.sale_number ? String(sale.sale_number) : 'Sale'}
      eyebrow="Receipt"
      accent={CASHIER_ACCENT.main}
      onBack={() => router.back()}
      refreshing={refreshing}
      onRefresh={async () => {
        setRefreshing(true);
        await reload();
        setRefreshing(false);
      }}
    >
      {notice ? <Banner kind="success" message={String(notice)} /> : null}
      {error ? <Banner kind="error" message={error} actionLabel="Retry" onAction={reload} /> : null}

      {loading && !data ? (
        <LoadingView label="Loading sale…" />
      ) : error && !sale ? (
        <ErrorView message={error} onRetry={reload} />
      ) : sale ? (
        <>
          <DataCard
            title={formatMoney(sale.total ?? 0)}
            subtitle={sale.payment_summary ?? undefined}
            badge={sale.sale_type ?? undefined}
            badgeTone="success"
          >
            <View>
              <KV label="Date" value={formatDateTime(sale.created_at)} />
              <KV label="Customer" value={sale.customer?.name ?? 'Walk-in customer'} />
              <KV label="Cashier" value={sale.cashier?.name ?? null} />
              <KV label="Branch" value={sale.branch?.name ?? null} />
              <KV label="Payment status" value={paymentStatusLabel(sale.payment_status)} />
              <KV label="Paid" value={formatMoney(sale.amount_paid ?? 0)} tone="success" />
              <KV label="Balance" value={formatMoney(due)} tone={due > 0.005 ? 'warning' : 'success'} />
            </View>
          </DataCard>

          {sale?.id != null ? <InvoiceButton rolePrefix="cashier" kind="sales" id={sale.id} /> : null}
          {sale?.id != null && !monitor && due > 0.005 ? (
            <InvoicePayButton
              balance={due}
              accent={CASHIER_ACCENT.main}
              onPress={() => router.push({ pathname: '/cashier/sale-pay', params: { id: String(sale.id) } })}
            />
          ) : null}

          <GroupLabel>Items</GroupLabel>
          {items.length === 0 ? (
            <DataCard title="No line items" />
          ) : (
            items.map((it, i) => (
              <DataCard
                key={String(it.id ?? i)}
                title={it.product?.name ?? it.name ?? `Item ${i + 1}`}
                subtitle={it.product?.brand ?? undefined}
                badge={formatMoney(it.total ?? 0)}
                badgeTone="gold"
                lines={[
                  `${it.quantity ?? 0} × ${formatMoney(it.unit_price ?? 0)}`,
                  it.volume ? `${it.volume}ml${it.variant ? ` · ${it.variant}` : ''}` : null,
                ].filter(Boolean) as string[]}
              />
            ))
          )}
        </>
      ) : null}

      <BusyOverlay visible={refreshing} />
    </AdminPage>
  );
}
