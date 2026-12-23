import { InvoicePayScreen } from '../../components/InvoicePayScreen';
import { CC_ACCENT } from '../../lib/theme';

export default function CareSalePay() {
  return <InvoicePayScreen rolePrefix="care" accent={CC_ACCENT.main} eyebrow="Customer Care" />;
}
