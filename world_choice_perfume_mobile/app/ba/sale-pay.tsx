import { InvoicePayScreen } from '../../components/InvoicePayScreen';
import { baMenu } from '../../components/basidebar';
import { BA_ACCENT } from '../../lib/theme';

export default function BaSalePay() {
  return (
    <InvoicePayScreen
      rolePrefix="ba"
      accent={BA_ACCENT.main}
      menuOpen={baMenu.open}
      eyebrow="Branch Admin"
    />
  );
}
