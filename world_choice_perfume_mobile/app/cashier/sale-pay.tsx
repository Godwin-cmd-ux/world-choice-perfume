import { InvoicePayScreen } from '../../components/InvoicePayScreen';
import { cashierMenu } from '../../components/cashiersidebar';
import { CASHIER_ACCENT } from '../../lib/theme';

export default function CashierSalePay() {
  return (
    <InvoicePayScreen
      rolePrefix="cashier"
      accent={CASHIER_ACCENT.main}
      menuOpen={cashierMenu.open}
      eyebrow="Cashier"
    />
  );
}
