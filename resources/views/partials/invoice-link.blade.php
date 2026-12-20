@php
    $invoiceHref = !empty($orderId) ? route('invoices.orders', $orderId) : route('invoices.sales', $saleId);
    $invoiceSize = ($compact ?? false) ? 'text-xs' : 'text-sm';
@endphp
<a href="{{ $invoiceHref }}" class="inline-flex items-center gap-1 text-rose-700 hover:text-rose-900 hover:underline font-medium {{ $invoiceSize }} ml-2" title="Download Invoice" aria-label="Download Invoice"><i class="fas fa-file-invoice"></i> Download Invoice</a>
