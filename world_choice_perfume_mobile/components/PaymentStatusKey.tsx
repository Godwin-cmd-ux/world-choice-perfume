import { StyleSheet, Text, View } from 'react-native';
import { COLORS, RADIUS } from '../lib/theme';
import { paymentStatusTint } from '../lib/paymentStatus';

/**
 * Colour key shown above the sales list. It tells a new user what each row
 * colour means: green completed, orange billed, blue partially paid.
 */
export function PaymentStatusKey() {
  const paid = paymentStatusTint('paid');
  const pending = paymentStatusTint('pending');
  const partial = paymentStatusTint('partially_paid');

  return (
    <View style={styles.wrap}>
      <Text style={styles.title}>Colour key</Text>
      <View style={styles.row}>
        <Swatch color={paid.dot} border={paid.border} label="Completed — paid in full" />
        <Swatch color={pending.dot} border={pending.border} label="Billed — unpaid bill" />
        <Swatch color={partial.dot} border={partial.border} label="Partially paid — balance remains" />
      </View>
      <Text style={styles.hint}>The card colour shows the sale status.</Text>
    </View>
  );
}

function Swatch({ color, border, label }: { color: string; border: string; label: string }) {
  return (
    <View style={styles.item}>
      <View style={[styles.square, { backgroundColor: border }]} />
      <Text style={styles.itemText}>{label}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  wrap: {
    backgroundColor: COLORS.surface,
    borderWidth: 1,
    borderColor: COLORS.border,
    borderRadius: RADIUS.md,
    paddingHorizontal: 12,
    paddingVertical: 10,
    gap: 6,
  },
  title: {
    color: COLORS.textSecondary,
    fontSize: 10.5,
    fontWeight: '800',
    letterSpacing: 1.2,
    textTransform: 'uppercase',
  },
  row: { flexDirection: 'row', flexWrap: 'wrap', gap: 10 },
  item: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  square: { width: 11, height: 11, borderRadius: 3 },
  itemText: { color: COLORS.textSecondary, fontSize: 12 },
  hint: { color: COLORS.textMuted, fontSize: 11 },
});
