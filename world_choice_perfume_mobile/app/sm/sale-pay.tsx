import { InvoicePayScreen } from '../../components/InvoicePayScreen';
import { smMenu } from '../../components/smsidebar';
import { SM_ACCENT } from '../../lib/theme';

export default function SmSalePay() {
  return (
    <InvoicePayScreen
      rolePrefix="sm"
      accent={SM_ACCENT.main}
      menuOpen={smMenu.open}
      eyebrow="Stock Manager"
    />
  );
}
