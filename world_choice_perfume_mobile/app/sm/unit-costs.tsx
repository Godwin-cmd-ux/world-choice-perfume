import { Ionicons } from '@expo/vector-icons';
import { router } from 'expo-router';
import { useEffect, useMemo, useRef, useState } from 'react';
import { KeyboardAvoidingView, Modal, Platform, Pressable, StyleSheet, Text, View } from 'react-native';
import { AuthField, Banner } from '../../components/authkit';
import {
  AdminPage,
  BusyOverlay,
  Chip,
  ChipRow,
  DataCard,
  GroupLabel,
  StatGrid,
  StatTile,
  messageOf,
  useAsyncData,
} from '../../components/adminkit';
import { EmptyView, ErrorView, GoldButton, LoadingView } from '../../components/ui';
import { formatDate, formatMoney } from '../../lib/format';
import {
  assignUnitCost,
  fetchSmScope,
  fetchUnitCosts,
  type SmUnitCostRow,
  type SmUnitCostsPayload,
} from '../../lib/smApi';
import { COLORS, RADIUS, SM_ACCENT } from '../../lib/theme';
import { smMenu } from '../../components/smsidebar';

/**
 * Stock Administration → Unit Costs, for HQ Mikocheni.
 *
 * The mobile twin of the website's Unit Costs module: products waiting for a
 * confidential unit cost, the server-side deadline countdown, and the list of
 * products whose cost has been assigned. Only the HQ manager (and the Super
 * Admin on the website) can open it; the API answers 403 for every other
 * branch, and the sidebar link is hidden from them.
 */
export default function SmUnitCosts() {
  // The scope call is open to every stock manager; the Unit Costs data itself
  // is only requested once the server says this user may see it. Keeping the
  // two apart means a branch manager opening a stale deep link gets a friendly
  // message instead of a 403 that signs them out.
  const { data: scope, loading: scopeLoading, error: scopeError } = useAsyncData(fetchSmScope, []);

  if (scopeLoading) {
    return (
      <AdminPage title="Unit Costs" eyebrow="HQ Mikocheni" onMenu={smMenu.open} accent={SM_ACCENT.main} onBack={() => router.back()}>
        <LoadingView label="Checking access…" />
      </AdminPage>
    );
  }

  if (scopeError || !scope?.can_manage_unit_costs) {
    return (
      <AdminPage title="Unit Costs" eyebrow="HQ Mikocheni" onMenu={smMenu.open} accent={SM_ACCENT.main} onBack={() => router.back()}>
        <Banner
          kind="error"
          message="Unit costs are reserved for the HQ Mikocheni stock manager."
        />
      </AdminPage>
    );
  }

  return <UnitCostsBody />;
}

function UnitCostsBody() {
  const { data, error, loading, refreshing, refresh, reload } = useAsyncData<SmUnitCostsPayload>(
    fetchUnitCosts,
    [],
  );

  const [tab, setTab] = useState<'pending' | 'assigned'>('pending');
  const [editing, setEditing] = useState<SmUnitCostRow | null>(null);
  const [unitCost, setUnitCost] = useState('');
  const [sellingPrice, setSellingPrice] = useState('');
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});

  // The server sends the deadline as `remaining_seconds`; tick locally so the
  // countdown moves without polling.
  const [now, setNow] = useState(Date.now());
  const loadedAt = useRef(Date.now());
  useEffect(() => {
    loadedAt.current = Date.now();
    setNow(Date.now());
  }, [data?.server_now]);
  useEffect(() => {
    const t = setInterval(() => setNow(Date.now()), 30_000);
    return () => clearInterval(t);
  }, []);

  const pending = data?.pending ?? [];
  const assigned = data?.assigned ?? [];
  const counts = data?.counts;

  const remainingFor = (row: SmUnitCostRow): number | null => {
    if (row.remaining_seconds == null) return null;
    const elapsed = Math.max(0, (now - loadedAt.current) / 1000);
    return Math.max(0, row.remaining_seconds - elapsed);
  };

  const countdown = (row: SmUnitCostRow): string => {
    if (row.overdue) return 'Overdue — HQ notified';
    const remaining = remainingFor(row);
    if (remaining == null) return 'No deadline';
    const days = Math.floor(remaining / 86400);
    const hours = Math.floor((remaining % 86400) / 3600);
    const minutes = Math.floor((remaining % 3600) / 60);
    if (days > 0) return `${days}d ${hours}h left`;
    if (hours > 0) return `${hours}h ${minutes}m left`;
    return `${minutes}m left`;
  };

  const openEditor = (row: SmUnitCostRow) => {
    setEditing(row);
    setUnitCost(row.unit_cost != null ? String(row.unit_cost) : '');
    setSellingPrice(row.selling_price != null ? String(row.selling_price) : '');
    setFormError(null);
    setFieldErrors({});
  };

  const save = async () => {
    if (!editing || busy) return;
    setBusy(true);
    setFormError(null);
    setFieldErrors({});
    try {
      await assignUnitCost(editing.product_id, {
        unit_cost: Number(unitCost),
        selling_price: sellingPrice.trim() === '' ? null : Number(sellingPrice),
      });
      setEditing(null);
      await reload();
    } catch (e) {
      const fields = (e as { fields?: Record<string, string> })?.fields;
      if (fields && Object.keys(fields).length > 0) setFieldErrors(fields);
      setFormError(messageOf(e));
    } finally {
      setBusy(false);
    }
  };

  const rows = tab === 'pending' ? pending : assigned;
  const subtitle = useMemo(
    () => (counts ? `${counts.pending} pending · ${counts.assigned} assigned` : ''),
    [counts],
  );

  return (
    <AdminPage
      title="Unit Costs"
      eyebrow="HQ Mikocheni"
      onMenu={smMenu.open}
      accent={SM_ACCENT.main}
      onBack={() => router.back()}
      refreshing={refreshing}
      onRefresh={refresh}
    >
      {error ? <Banner kind="error" message={error} actionLabel="Retry" onAction={reload} /> : null}

      <Text style={styles.intro}>
        Confidential. A product registered without a unit cost waits here; HQ is notified once the
        countdown ends. Branch screens never see these values.
      </Text>

      <StatGrid>
        <StatTile label="Pending" value={counts?.pending ?? 0} hint="Waiting for a cost" />
        <StatTile
          label="Overdue"
          value={counts?.overdue ?? 0}
          hint="Deadline passed"
          tone={counts?.overdue ? 'danger' : 'success'}
        />
        <StatTile label="Assigned" value={counts?.assigned ?? 0} hint="Costs on record" tone="info" />
        <StatTile
          label="Deadline"
          value={`${data?.deadline_hours ?? 48}h`}
          hint="Server-timed"
          tone="warning"
        />
      </StatGrid>

      <ChipRow>
        <Chip label="Pending" active={tab === 'pending'} onPress={() => setTab('pending')} badge={counts?.pending ?? 0} />
        <Chip label="Assigned" active={tab === 'assigned'} onPress={() => setTab('assigned')} badge={counts?.assigned ?? 0} />
      </ChipRow>
      {subtitle ? <Text style={styles.subtitle}>{subtitle}</Text> : null}

      {loading ? (
        <LoadingView label="Loading unit costs…" />
      ) : error && !data ? (
        <ErrorView message={error} onRetry={reload} />
      ) : rows.length === 0 ? (
        <EmptyView
          icon="lock-closed-outline"
          title={tab === 'pending' ? 'Nothing is waiting' : 'No cost has been assigned yet'}
          hint={
            tab === 'pending'
              ? 'Products registered without a unit cost appear here automatically.'
              : 'Assign a cost from the Pending tab and it moves here.'
          }
        />
      ) : (
        rows.map((row) => (
          <DataCard
            key={`${tab}-${row.product_id}`}
            title={row.product_name}
            subtitle={[row.product_brand, row.product_category].filter(Boolean).join(' · ')}
            badge={
              tab === 'pending'
                ? row.overdue
                  ? 'Overdue'
                  : 'Pending'
                : formatMoney(row.unit_cost)
            }
            badgeTone={tab === 'pending' ? (row.overdue ? 'danger' : 'warning') : 'success'}
            lines={[
              `Selling price: ${row.selling_price != null ? formatMoney(row.selling_price) : 'Not set'}`,
              tab === 'pending'
                ? `${countdown(row)}${row.branch_name ? ` · from ${row.branch_name}` : ''}`
                : `Unit cost assigned${row.unit_cost_assigned_at ? ` ${formatDate(row.unit_cost_assigned_at)}` : ''}`,
              row.registered_at ? `Registered ${formatDate(row.registered_at)}` : null,
            ]}
          >
            <Pressable
              onPress={() => openEditor(row)}
              style={({ pressed }) => [styles.assignBtn, pressed && styles.pressed]}
              accessibilityRole="button"
            >
              <Ionicons name="create-outline" size={15} color={SM_ACCENT.light} />
              <Text style={styles.assignText}>
                {tab === 'pending' ? 'Assign unit cost' : 'Edit cost'}
              </Text>
            </Pressable>
          </DataCard>
        ))
      )}

      <Modal
        visible={editing !== null}
        transparent
        animationType="fade"
        onRequestClose={() => setEditing(null)}
      >
        <KeyboardAvoidingView
          style={styles.backdrop}
          behavior={Platform.OS === 'ios' ? 'padding' : undefined}
        >
          <View style={styles.modalCard}>
            <View style={styles.modalHead}>
              <View style={{ flex: 1 }}>
                <Text style={styles.modalTitle} numberOfLines={2}>
                  {editing?.product_name ?? 'Unit cost'}
                </Text>
                <Text style={styles.modalSub}>Confidential — HQ Mikocheni only</Text>
              </View>
              <Pressable onPress={() => setEditing(null)} hitSlop={10} accessibilityLabel="Close">
                <Ionicons name="close" size={20} color={COLORS.textMuted} />
              </Pressable>
            </View>

            {formError ? <Banner kind="error" message={formError} /> : null}

            <GroupLabel>Pricing</GroupLabel>
            <AuthField
              label="Unit cost (TZS)"
              value={unitCost}
              onChangeText={setUnitCost}
              placeholder="e.g. 15000"
              icon="lock-closed-outline"
              keyboardType="numeric"
              error={fieldErrors.unit_cost}
            />
            <AuthField
              label="Selling price (TZS) — optional"
              value={sellingPrice}
              onChangeText={setSellingPrice}
              placeholder="Keep the current price"
              icon="cash-outline"
              keyboardType="numeric"
              error={fieldErrors.selling_price}
            />
            <Text style={styles.hint}>
              Saving the cost moves the product from Pending to Assigned and stops its deadline.
            </Text>

            <GoldButton
              label="Save unit cost"
              icon="checkmark-circle-outline"
              loading={busy}
              disabled={!unitCost.trim()}
              onPress={save}
              style={{ marginTop: 12 }}
            />

            <BusyOverlay visible={busy} label="Saving…" />
          </View>
        </KeyboardAvoidingView>
      </Modal>
    </AdminPage>
  );
}

const styles = StyleSheet.create({
  intro: { color: COLORS.textSecondary, fontSize: 12.5, lineHeight: 18 },
  subtitle: { color: COLORS.textMuted, fontSize: 12 },
  assignBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 6,
    marginTop: 10,
    paddingVertical: 8,
    borderRadius: RADIUS.pill,
    borderWidth: 1,
    borderColor: SM_ACCENT.border,
    backgroundColor: SM_ACCENT.soft,
  },
  assignText: { color: SM_ACCENT.light, fontSize: 12.5, fontWeight: '700' },
  pressed: { opacity: 0.75 },
  backdrop: {
    flex: 1,
    backgroundColor: 'rgba(0,0,0,0.65)',
    justifyContent: 'center',
    padding: 18,
  },
  modalCard: {
    backgroundColor: COLORS.bgRaised,
    borderRadius: RADIUS.lg,
    borderWidth: 1,
    borderColor: COLORS.border,
    padding: 16,
    gap: 10,
  },
  modalHead: { flexDirection: 'row', alignItems: 'flex-start', gap: 10 },
  modalTitle: { color: COLORS.text, fontSize: 17, fontWeight: '800' },
  modalSub: { color: SM_ACCENT.main, fontSize: 11, letterSpacing: 1, textTransform: 'uppercase', marginTop: 3 },
  hint: { color: COLORS.textMuted, fontSize: 11.5, lineHeight: 16 },
});
