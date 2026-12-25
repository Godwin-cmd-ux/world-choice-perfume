{{-- Colour key for the sales lists. Matches InvoicePaymentService::statusRowClass. --}}
<div class="flex flex-wrap items-center gap-x-5 gap-y-2 bg-white rounded-xl shadow px-4 py-3 mb-4 text-xs text-gray-600">
    <span class="font-semibold text-gray-500 uppercase tracking-wide text-[11px]">Colour key:</span>
    <span class="inline-flex items-center gap-1.5">
        <span class="inline-block w-3 h-3 rounded-sm bg-green-500"></span>
        Completed sale — paid in full
    </span>
    <span class="inline-flex items-center gap-1.5">
        <span class="inline-block w-3 h-3 rounded-sm bg-amber-500"></span>
        Billed sale — unpaid bill
    </span>
    <span class="inline-flex items-center gap-1.5">
        <span class="inline-block w-3 h-3 rounded-sm bg-blue-500"></span>
        Partially paid sale — balance remains
    </span>
    <span class="text-gray-400">The row colour shows the sale status.</span>
</div>
