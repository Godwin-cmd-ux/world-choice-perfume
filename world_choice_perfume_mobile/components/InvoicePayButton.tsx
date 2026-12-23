import { Ionicons } from '@expo/vector-icons';
import { Pressable, StyleSheet, Text } from 'react-native';
import { formatMoney } from '../lib/format';
import { COLORS, RADIUS } from '../lib/theme';

/**
 * The "Pay Invoice" entry shown on a sale receipt whenever money is still
 * owed. The server still enforces who may receive a payment.
 */
export function InvoicePayButton({
  balance,
  onPress,
  accent,
}: {
  balance: number;
  onPress: () => void;
  accent: string;
}) {
  if (!(balance > 0.005)) return null;

  return (
    <Pressable
      onPress={onPress}
      style={({ pressed }) => [styles.button, { borderColor: accent }, pressed && { opacity: 0.7 }]}
      accessibilityRole="button"
      accessibilityLabel="Pay Invoice"
    >
      <Ionicons name="cash-outline" size={15} color={accent} />
      <Text style={[styles.text, { color: accent }]}>Pay Invoice · {formatMoney(balance)}</Text>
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
    backgroundColor: COLORS.surface,
    borderRadius: RADIUS.pill,
    paddingHorizontal: 14,
    paddingVertical: 8,
    marginTop: 8,
  },
  text: { fontSize: 12.5, fontWeight: '800' },
});
