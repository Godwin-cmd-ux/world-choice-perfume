import { Ionicons } from '@expo/vector-icons';
import { useState } from 'react';
import { ActivityIndicator, Alert, Pressable, StyleSheet, Text } from 'react-native';
import { downloadInvoice, type InvoiceKind, type InvoiceRolePrefix } from '../lib/invoice';
import { COLORS, RADIUS } from '../lib/theme';

/**
 * The one "Download Invoice" button used across the staff screens. It only
 * shows itself where the caller places it (sales rows, served orders); the
 * server checks access on every download regardless.
 */
export function InvoiceButton({
  rolePrefix,
  kind,
  id,
  monitorBranch,
}: {
  rolePrefix: InvoiceRolePrefix;
  kind: InvoiceKind;
  id: number | string;
  monitorBranch?: number | string | null;
}) {
  const [busy, setBusy] = useState(false);

  const start = async () => {
    if (busy) return;
    setBusy(true);
    try {
      await downloadInvoice(rolePrefix, kind, id, monitorBranch);
    } catch (e) {
      Alert.alert('Download Invoice', String((e as { message?: string }).message ?? e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Pressable
      onPress={start}
      disabled={busy}
      style={({ pressed }) => [styles.button, pressed && { opacity: 0.7 }, busy && { opacity: 0.55 }]}
      accessibilityRole="button"
      accessibilityLabel="Download Invoice"
    >
      {busy ? (
        <ActivityIndicator size="small" color={COLORS.gold} />
      ) : (
        <Ionicons name="document-text-outline" size={14} color={COLORS.gold} />
      )}
      <Text style={styles.text}>{busy ? 'Preparing…' : 'Download Invoice'}</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  button: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    alignSelf: 'flex-start',
    borderWidth: 1,
    borderColor: COLORS.goldBorder,
    backgroundColor: COLORS.surface,
    borderRadius: RADIUS.pill,
    paddingHorizontal: 12,
    paddingVertical: 7,
    marginTop: 8,
  },
  text: { color: COLORS.gold, fontSize: 12, fontWeight: '800' },
});
