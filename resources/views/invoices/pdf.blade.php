<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Invoice {{ $invoice['invoice_number'] }}</title>
    <style>
        @page { margin: 26px 30px 54px 30px; }
        * { box-sizing: border-box; }
        body {
            font-family: "DejaVu Sans", Arial, sans-serif;
            font-size: 10.5px;
            color: #2b2622;
            margin: 0;
        }
        .muted { color: #8a7d70; }
        .gold { color: #a67c1a; }

        /* Header */
        .header { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .header td { vertical-align: top; }
        .brand { width: 62%; }
        .logo { width: 58px; height: 58px; border-radius: 29px; border: 2px solid #d9b25a; }
        .brand-name {
            font-size: 21px;
            font-weight: bold;
            letter-spacing: 1.2px;
            color: #241f1a;
            margin-left: 10px;
        }
        .brand-tag { font-size: 9px; letter-spacing: 2.4px; text-transform: uppercase; color: #a67c1a; margin-left: 10px; }
        .brand-contact { font-size: 9.5px; color: #5f554b; line-height: 15px; padding-top: 4px; }
        .doc-box {
            width: 38%;
            border: 1px solid #e4d6b4;
            border-radius: 6px;
            background: #fbf7ec;
            padding: 10px 12px;
        }
        .doc-title { font-size: 19px; font-weight: bold; letter-spacing: 3px; color: #a67c1a; text-align: right; }
        .doc-row { width: 100%; border-collapse: collapse; margin-top: 3px; }
        .doc-row td { font-size: 9.5px; padding: 1.5px 0; }
        .doc-row td.label { color: #8a7d70; }
        .doc-row td.value { text-align: right; font-weight: bold; color: #241f1a; }

        .rule { height: 2px; background: #d9b25a; margin: 6px 0 14px 0; }

        /* Parties */
        .parties { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .parties td { vertical-align: top; width: 50%; }
        .party { padding: 9px 12px; border: 1px solid #ece4d6; border-radius: 6px; }
        .party-title { font-size: 8.5px; text-transform: uppercase; letter-spacing: 1.4px; color: #a67c1a; font-weight: bold; margin-bottom: 4px; }
        .party-name { font-size: 12px; font-weight: bold; color: #241f1a; }
        .party-line { font-size: 9.5px; color: #5f554b; line-height: 14px; }

        /* Items */
        table.items { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        table.items thead th {
            background: #241f1a;
            color: #f7efe0;
            font-size: 8.8px;
            letter-spacing: 1px;
            text-transform: uppercase;
            text-align: left;
            padding: 7px 8px;
        }
        table.items thead th.num, table.items tbody td.num { text-align: right; }
        table.items thead th.center, table.items tbody td.center { text-align: center; }
        table.items tbody td {
            padding: 7px 8px;
            border-bottom: 1px solid #eee6d8;
            vertical-align: top;
            font-size: 10px;
        }
        table.items tbody tr:nth-child(even) td { background: #fcfaf5; }
        .item-name { font-weight: bold; color: #241f1a; }
        .item-brand { font-size: 8.5px; color: #8a7d70; }

        /* Totals + notes */
        .lower { width: 100%; border-collapse: collapse; page-break-inside: avoid; }
        .lower > tbody > tr > td { vertical-align: top; }
        .notes { width: 62%; padding-right: 14px; }
        .notes-title { font-size: 8.8px; text-transform: uppercase; letter-spacing: 1.2px; color: #a67c1a; font-weight: bold; margin-bottom: 4px; }
        .notes-text { font-size: 9.5px; color: #5f554b; line-height: 14px; }
        .totals { width: 38%; border-collapse: collapse; border: 1px solid #e4d6b4; border-radius: 6px; page-break-inside: avoid; }
        .totals td { padding: 6px 10px; font-size: 10px; border-bottom: 1px solid #f0e8d8; }
        .totals td.amt { text-align: right; font-weight: bold; }
        .totals tr.grand td { background: #241f1a; color: #f7efe0; font-size: 11.5px; font-weight: bold; border-bottom: 0; }
        .totals tr.due td { background: #fbf3e2; color: #7c4a00; font-weight: bold; }
        .totals tr.due.paid td { background: #edf7ef; color: #1c6b3a; }

        .badge { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 8.5px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.6px; }
        .badge-paid { background: #e5f4e9; color: #1c6b3a; }
        .badge-pending { background: #fdf0d8; color: #8a5a00; }
        .badge-partial { background: #e6effa; color: #1f4f8a; }
        .badge-refunded { background: #f1ece6; color: #5f554b; }
        .pay-history { margin-top: 6px; }
        .pay-history-row { font-size: 9px; color: #5f554b; line-height: 14px; }

        /* Policies + closing */
        .policies { margin-top: 16px; padding: 10px 12px; background: #fbf7ec; border: 1px solid #eee2c8; border-radius: 6px; page-break-inside: avoid; }
        .policies-title { font-size: 8.8px; text-transform: uppercase; letter-spacing: 1.2px; color: #a67c1a; font-weight: bold; margin-bottom: 5px; }
        .policies ul { margin: 0; padding-left: 14px; }
        .policies li { font-size: 9.2px; color: #5f554b; line-height: 14.5px; margin-bottom: 2px; }
        .closing { margin-top: 14px; text-align: center; page-break-inside: avoid; }
        .closing .thanks { font-size: 13px; font-weight: bold; color: #241f1a; letter-spacing: 0.4px; }
        .closing .line { font-size: 9.5px; color: #8a7d70; margin-top: 3px; }
        .footer-brand { font-size: 8.5px; letter-spacing: 2px; text-transform: uppercase; color: #a67c1a; margin-top: 6px; }
    </style>
</head>
<body>
    @php
        $money = fn ($v) => 'TZS ' . number_format((float) $v, 2);
        $customer = is_array($invoice['customer'] ?? null) ? $invoice['customer'] : [];
        $branch = is_array($invoice['branch'] ?? null) ? $invoice['branch'] : [];
        $paymentStatus = strtolower((string) ($invoice['payment_status'] ?? ''));
        $statusBadge = in_array($paymentStatus, ['paid', 'completed'], true)
            ? ['PAID', 'badge-paid']
            : (in_array($paymentStatus, ['partially_paid', 'partial'], true)
                ? ['PARTIALLY PAID', 'badge-partial']
                : ($paymentStatus === 'refunded' ? ['REFUNDED', 'badge-refunded'] : ['PAYMENT PENDING', 'badge-pending']));
    @endphp

    <table class="header">
        <tr>
            <td class="brand">
                <table>
                    <tr>
                        @if($logo)
                            <td style="width:62px;"><img src="{{ $logo }}" class="logo" alt="World Choice Perfume"></td>
                        @endif
                        <td>
                            <div class="brand-name">{{ $business['name'] }}</div>
                            <div class="brand-tag">Luxury Fragrances &amp; Perfumes</div>
                        </td>
                    </tr>
                </table>
                <div class="brand-contact">
                    @if($business['phone'])<div>Tel: {{ $business['phone'] }}@if($business['whatsapp'] && $business['whatsapp'] !== $business['phone']) &nbsp;·&nbsp; WhatsApp: {{ $business['whatsapp'] }}@endif</div>@endif
                    @if($business['email'])<div>Email: {{ $business['email'] }}</div>@endif
                    @if($business['address'])<div>{{ $business['address'] }}</div>@endif
                    @if($business['hours'])<div>{{ $business['hours'] }}</div>@endif
                </div>
            </td>
            <td class="doc-box">
                <div class="doc-title">INVOICE</div>
                <table class="doc-row">
                    <tr><td class="label">Invoice No.</td><td class="value">{{ $invoice['invoice_number'] }}</td></tr>
                    <tr><td class="label">Issue Date</td><td class="value">{{ $invoice['issued_at'] }}</td></tr>
                    @if(!empty($invoice['sale_number']))
                        <tr><td class="label">Sale Ref.</td><td class="value">{{ $invoice['sale_number'] }}</td></tr>
                    @endif
                    @if(!empty($invoice['order_number']))
                        <tr><td class="label">Order Ref.</td><td class="value">{{ $invoice['order_number'] }}</td></tr>
                    @endif
                    <tr><td class="label">Status</td><td class="value"><span class="badge {{ $statusBadge[1] }}">{{ $statusBadge[0] }}</span></td></tr>
                </table>
            </td>
        </tr>
    </table>

    <div class="rule"></div>

    <table class="parties">
        <tr>
            <td style="padding-right:6px;">
                <div class="party">
                    <div class="party-title">Bill To</div>
                    <div class="party-name">{{ ($customer['name'] ?? '') !== '' ? $customer['name'] : 'Walk-in Customer' }}</div>
                    @if(!empty($customer['phone']))<div class="party-line">{{ $customer['phone'] }}</div>@endif
                    @if(!empty($customer['email']))<div class="party-line">{{ $customer['email'] }}</div>@endif
                    @if(!empty($customer['whatsapp']) && ($customer['whatsapp'] ?? '') !== ($customer['phone'] ?? ''))<div class="party-line">WhatsApp: {{ $customer['whatsapp'] }}</div>@endif
                    @if(!empty($customer['id']))<div class="party-line muted">Customer ID: {{ $customer['id'] }}</div>@endif
                </div>
            </td>
            <td style="padding-left:6px;">
                <div class="party">
                    <div class="party-title">Issued By</div>
                    <div class="party-name">{{ $branch['name'] ?? $business['name'] }}</div>
                    @if(!empty($branch['address']))<div class="party-line">{{ $branch['address'] }}</div>@endif
                    @if(!empty($invoice['cashier_name']))<div class="party-line">Served by: {{ $invoice['cashier_name'] }}</div>@endif
                    @if(!empty($invoice['notes']))<div class="party-line muted">{{ $invoice['notes'] }}</div>@endif
                </div>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th class="center" style="width:5%;">#</th>
                <th style="width:45%;">Product</th>
                <th class="center" style="width:9%;">Qty</th>
                <th class="num" style="width:15%;">Unit Price</th>
                <th class="num" style="width:11%;">Discount</th>
                <th class="num" style="width:15%;">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @forelse($invoice['items'] as $index => $item)
                <tr>
                    <td class="center">{{ $index + 1 }}</td>
                    <td>
                        <div class="item-name">{{ $item['name'] }}</div>
                        @if(!empty($item['brand']))<div class="item-brand">{{ $item['brand'] }}</div>@endif
                    </td>
                    <td class="center">{{ $item['quantity'] }}</td>
                    <td class="num">{{ $money($item['unit_price']) }}</td>
                    <td class="num">—</td>
                    <td class="num">{{ $money($item['line_total']) }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="center muted">No items recorded for this transaction.</td></tr>
            @endforelse
        </tbody>
    </table>

    <table class="lower">
        <tr>
            <td class="notes">
                <div class="notes-title">Payment Details</div>
                <div class="notes-text">
                    @php
                        $methods = collect([
                            !empty($invoice['payment_method']) ? str_replace('_', ' ', ucfirst((string) $invoice['payment_method'])) : null,
                            $invoice['payment_summary'] ?? null,
                        ])->filter()->unique()->implode(' · ');
                    @endphp
                    {{ $methods !== '' ? $methods : 'Payment method not recorded.' }}
                    @if(!empty($invoice['payments']))
                        <div class="pay-history">
                            <div class="notes-title" style="margin-top:8px;">Payment History</div>
                            @foreach($invoice['payments'] as $payment)
                                <div class="pay-history-row">
                                    {{ \Carbon\Carbon::parse($payment['paid_at'] ?? $payment['created_at'] ?? now())->timezone('Africa/Dar_es_Salaam')->format('d M Y H:i') }} —
                                    {{ str_replace('_', ' ', ucfirst((string) ($payment['method'] ?? 'cash'))) }}:
                                    {{ $money($payment['amount'] ?? 0) }}
                                    @if(!empty($payment['reference'])) (Ref: {{ $payment['reference'] }}) @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </td>
            <td style="width:38%;">
                <table class="totals">
                    <tr><td>Subtotal</td><td class="amt">{{ $money($invoice['subtotal']) }}</td></tr>
                    @if((float) $invoice['discount'] > 0)
                        <tr><td>Discount</td><td class="amt">- {{ $money($invoice['discount']) }}</td></tr>
                    @endif
                    <tr><td>Tax</td><td class="amt">Not applicable</td></tr>
                    <tr class="grand"><td>Total</td><td class="amt">{{ $money($invoice['total']) }}</td></tr>
                    <tr><td>Amount Paid</td><td class="amt">{{ $money($invoice['amount_paid']) }}</td></tr>
                    <tr class="due {{ (float) $invoice['balance'] <= 0 ? 'paid' : '' }}">
                        <td>{{ (float) $invoice['balance'] <= 0 ? 'Fully Paid' : 'Outstanding Balance' }}</td>
                        <td class="amt">{{ $money($invoice['balance']) }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <div class="policies">
        <div class="policies-title">Invoice Policies</div>
        <ul>
            <li>Keep this invoice as proof of purchase for any assistance with this transaction.</li>
            <li>Returns and exchanges are subject to World Choice Perfume's applicable return policy.</li>
            <li>Product condition and eligibility requirements apply to returns and exchanges.</li>
            <li>Please contact us with this invoice number for any question or clarification about this purchase.</li>
        </ul>
    </div>

    <div class="closing">
        <div class="thanks">Thank you for shopping with {{ $business['name'] }}.</div>
        <div class="line">We appreciate your trust in our fragrances and look forward to serving you again.</div>
        <div class="footer-brand">{{ $business['name'] }} &nbsp;·&nbsp; {{ $business['phone'] }} &nbsp;·&nbsp; {{ $business['email'] }}</div>
    </div>
</body>
</html>
