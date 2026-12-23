@extends('layouts.app')
@section('title', 'New Sale')
@section('header', 'New Sale')

@section('content')
{{-- The Super Admin account has no branch of its own, so an emergency sale
     states which branch's stock and sales day it belongs to. --}}
@if($branches->isNotEmpty())
    <div class="max-w-3xl mx-auto mb-4 bg-amber-50 border border-amber-200 rounded-xl p-4">
        <form method="GET" action="{{ route('cashier.sales.create') }}">
            <label for="emergency-branch" class="block text-xs font-semibold text-amber-900 mb-1">
                <i class="fas fa-triangle-exclamation mr-1"></i> Emergency sale — selling branch
            </label>
            <div class="flex flex-wrap items-center gap-3">
                <select id="emergency-branch" name="branch_id" onchange="this.form.submit()"
                    class="flex-1 min-w-[200px] rounded-lg border border-amber-300 bg-white px-3 py-2 text-sm text-gray-800">
                    @foreach($branches as $branch)
                        <option value="{{ $branch['id'] }}" @selected((int) $branch['id'] === $sellBranchId)>{{ $branch['name'] }}</option>
                    @endforeach
                </select>
                <noscript>
                    <button type="submit" class="rounded-lg bg-amber-600 px-3 py-2 text-sm font-semibold text-white">Load branch</button>
                </noscript>
            </div>
        </form>
        <p class="text-xs text-amber-800 mt-2">
            This sale deducts stock from the branch chosen here and is recorded against your Super Admin account as an emergency sale.
        </p>
    </div>
@endif

@include('partials.sale-form', [
    'formAction' => route('cashier.sales.store', $branches->isNotEmpty() ? ['branch_id' => $sellBranchId] : []),
    'draftRoute' => route('cashier.sales.draft', $branches->isNotEmpty() ? ['branch_id' => $sellBranchId] : []),
    'accent' => 'amber',
])
@endsection
