import { InvoicePayScreen } from '../../components/InvoicePayScreen';
import { sellerMenu } from '../../components/sellersidebar';
import { SELLER_ACCENT } from '../../lib/theme';

export default function SellerSalePay() {
  return (
    <InvoicePayScreen
      rolePrefix="seller"
      accent={SELLER_ACCENT.main}
      menuOpen={sellerMenu.open}
      eyebrow="Seller"
    />
  );
}
