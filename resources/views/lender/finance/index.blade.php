<x-layouts.lender title="Finance">
    @php
        $kes = fn ($v): string => 'KES ' . number_format((float) $v, 2);
        $inputClass = 'rounded border border-line bg-white px-2 py-1 text-sm';
    @endphp

    <div class="space-y-4">
        <x-page-header subtitle="Double-entry ledger views, tax reporting, M-Pesa records, and operational payout resolution." />

        @if (session('status'))
            <div class="rounded-lg border border-brand-500 bg-brand-50 px-4 py-3 text-sm text-brand-900" role="status">
                {{ session('status') }}
            </div>
        @endif

        @error('payout')
            <div class="rounded-lg border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-800" role="alert">
                {{ $message }}
            </div>
        @enderror

        <x-tabs :tabs="$tabs" :active="$tab" />

        {{-- ================= JOURNAL ================= --}}
        @if ($tab === 'journal')
            <x-filter-bar :action="route('lender.finance.index')">
                <input type="hidden" name="tab" value="journal">
                <label class="text-sm">From
                    <input type="date" name="from" value="{{ $filters['from'] }}" class="{{ $inputClass }}">
                </label>
                <label class="text-sm">To
                    <input type="date" name="to" value="{{ $filters['to'] }}" class="{{ $inputClass }}">
                </label>
                <label class="text-sm">Account
                    <select name="account" class="{{ $inputClass }}">
                        <option value="">All accounts</option>
                        @foreach ($accounts as $a)
                            <option value="{{ $a->account_code }}" @selected($filters['account'] === $a->account_code)>
                                {{ $a->account_code }} · {{ $a->account_name }}
                            </option>
                        @endforeach
                    </select>
                </label>
            </x-filter-bar>

            <x-data-table
                :headings="['Entry', 'Posted', 'Description', 'Lines', 'Amount']"
                :is-empty="$entries->isEmpty()"
                empty-title="No journal entries"
                empty-text="Nothing matches these filters, or nothing has been posted yet."
            >
                @foreach ($entries as $e)
                    @php
                        $total = '0.00';
                        foreach ($e->items as $i) {
                            $total = bcadd($total, (string) $i->debit, 2);
                        }
                    @endphp
                    <tr class="align-top">
                        <td class="px-4 py-3 font-medium">{{ $e->entry_number }}</td>
                        <td class="px-4 py-3 whitespace-nowrap">{{ $e->posted_at?->format('d M Y H:i') }}</td>
                        <td class="px-4 py-3">{{ $e->description }}</td>
                        <td class="px-4 py-3">
                            @foreach ($e->items as $i)
                                <div class="text-xs tabular-nums">
                                    {{ $i->account?->account_code }} · {{ $i->account?->account_name }}
                                    @if (bccomp((string) $i->debit, '0.00', 2) > 0)
                                        <span class="font-medium">Dr {{ number_format((float) $i->debit, 2) }}</span>
                                    @else
                                        <span class="font-medium">Cr {{ number_format((float) $i->credit, 2) }}</span>
                                    @endif
                                </div>
                            @endforeach
                        </td>
                        <td class="px-4 py-3 tabular-nums whitespace-nowrap">{{ $kes($total) }}</td>
                    </tr>
                @endforeach
            </x-data-table>

            <x-pager :paginator="$entries" />
        @endif

        {{-- ================= TRIAL BALANCE ================= --}}
        @if ($tab === 'trial')
            <x-filter-bar :action="route('lender.finance.index')">
                <input type="hidden" name="tab" value="trial">
                <label class="text-sm">From
                    <input type="date" name="from" value="{{ $filters['from'] }}" class="{{ $inputClass }}">
                </label>
                <label class="text-sm">To
                    <input type="date" name="to" value="{{ $filters['to'] }}" class="{{ $inputClass }}">
                </label>
            </x-filter-bar>

            @if (count($trialRows) > 0)
                <div class="flex items-center gap-2 text-sm">
                    @if ($isBalanced)
                        <x-badge tone="success">Balanced</x-badge>
                        <span>Total debits equal total credits.</span>
                    @else
                        <x-badge tone="danger">Out of balance</x-badge>
                        <span>Total debits and credits differ. Investigate before relying on these figures.</span>
                    @endif
                </div>
            @endif

            <x-data-table
                :headings="['Code', 'Account', 'Type', 'Debits', 'Credits']"
                :is-empty="count($trialRows) === 0"
                empty-title="Nothing posted"
                empty-text="No journal lines fall in this date range."
            >
                @foreach ($trialRows as $r)
                    <tr>
                        <td class="px-4 py-3 font-medium">{{ $r['code'] }}</td>
                        <td class="px-4 py-3">{{ $r['name'] }}</td>
                        <td class="px-4 py-3">{{ ucwords(strtolower($r['type'])) }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ $kes($r['debit']) }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ $kes($r['credit']) }}</td>
                    </tr>
                @endforeach
                <tr class="font-semibold">
                    <td class="px-4 py-3" colspan="3">Totals</td>
                    <td class="px-4 py-3 tabular-nums">{{ $kes($grandDebit) }}</td>
                    <td class="px-4 py-3 tabular-nums">{{ $kes($grandCredit) }}</td>
                </tr>
            </x-data-table>
        @endif

        {{-- ================= EXCISE ================= --}}
        @if ($tab === 'excise')
            <div class="grid gap-4 sm:grid-cols-3">
                <x-card title="Owed to KRA (accrued)">
                    <p class="text-xl font-semibold tabular-nums">{{ $kes($accrued) }}</p>
                </x-card>
                <x-card title="Already remitted">
                    <p class="text-xl font-semibold tabular-nums">{{ $kes($remitted) }}</p>
                </x-card>
                <x-card title="Ledger vs general ledger">
                    <p class="text-sm tabular-nums">Excise ledger: {{ $kes($recorded) }}</p>
                    <p class="text-sm tabular-nums">GL credits to 2030: {{ $kes($glCredit) }}</p>
                    <p class="mt-1">
                        @if ($tiesOut)
                            <x-badge tone="success">Ties out</x-badge>
                        @else
                            <x-badge tone="warning">Does not tie out</x-badge>
                        @endif
                    </p>
                </x-card>
            </div>

            <x-filter-bar :action="route('lender.finance.index')">
                <input type="hidden" name="tab" value="excise">
                <label class="text-sm">Status
                    <select name="status" class="{{ $inputClass }}">
                        <option value="all" @selected($filters['status'] === 'all')>All</option>
                        <option value="accrued" @selected($filters['status'] === 'accrued')>Accrued</option>
                        <option value="remitted" @selected($filters['status'] === 'remitted')>Remitted</option>
                    </select>
                </label>
            </x-filter-bar>

            <x-data-table
                :headings="['Loan', 'Fee', 'Fee charged', 'Rate', 'Excise', 'Status', 'Remitted']"
                :is-empty="$exciseRows->isEmpty()"
                empty-title="No excise records"
                empty-text="Excise is recorded when a fee with excise duty is charged on a loan."
            >
                @foreach ($exciseRows as $r)
                    <tr>
                        <td class="px-4 py-3 font-medium">{{ $r->loan_number ?? '—' }}</td>
                        <td class="px-4 py-3">{{ $r->fee_name }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ $kes($r->fee_charged) }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ number_format((float) $r->excise_rate, 2) }}%</td>
                        <td class="px-4 py-3 tabular-nums">{{ $kes($r->excise_duty_amount) }}</td>
                        <td class="px-4 py-3">
                            @if ($r->remittance_status === 'remitted')
                                <x-badge tone="success">Remitted</x-badge>
                            @else
                                <x-badge tone="warning">{{ ucfirst((string) $r->remittance_status) }}</x-badge>
                            @endif
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap">{{ $r->remitted_at ? \Illuminate\Support\Carbon::parse($r->remitted_at)->format('d M Y') : '—' }}</td>
                    </tr>
                @endforeach
            </x-data-table>

            <x-pager :paginator="$exciseRows" />
        @endif

        {{-- ================= M-PESA ================= --}}
        @if ($tab === 'mpesa')
            <x-tabs :tabs="$sources" :active="$source" param="source" />

            @if ($source === 'c2b')
                <x-data-table
                    :headings="['Receipt', 'Received', 'Amount', 'Account ref', 'Phone', 'Matched']"
                    :is-empty="$mpesaRows->isEmpty()"
                    empty-title="No paybill payments"
                    empty-text="Payments arrive here when Safaricom confirms a paybill transaction."
                >
                    @foreach ($mpesaRows as $r)
                        <tr>
                            <td class="px-4 py-3 font-medium">{{ $r->trans_id }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $r->created_at?->format('d M Y H:i') }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $kes($r->trans_amount) }}</td>
                            <td class="px-4 py-3">{{ $r->bill_ref_number }}</td>
                            <td class="px-4 py-3">{{ $r->msisdn }}</td>
                            <td class="px-4 py-3">
                                @if ($r->is_reconciled)
                                    <x-badge tone="success">Reconciled</x-badge>
                                @else
                                    <x-badge tone="warning">Unreconciled</x-badge>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-data-table>
            @elseif ($source === 'stk')
                <x-data-table
                    :headings="['Requested', 'Loan', 'Phone', 'Amount', 'Receipt', 'Status', 'Result']"
                    :is-empty="$mpesaRows->isEmpty()"
                    empty-title="No STK requests"
                    empty-text="Requests appear here when a borrower presses Pay."
                >
                    @foreach ($mpesaRows as $r)
                        <tr>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $r->created_at?->format('d M Y H:i') }}</td>
                            <td class="px-4 py-3 font-medium">{{ $r->loan?->loan_number ?? '—' }}</td>
                            <td class="px-4 py-3">{{ $r->phone_number }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $kes($r->amount) }}</td>
                            <td class="px-4 py-3">{{ $r->mpesa_receipt_number ?? '—' }}</td>
                            <td class="px-4 py-3"><x-status-badge :status="(string) $r->status" /></td>
                            <td class="px-4 py-3">{{ $r->result_desc ?? '—' }}</td>
                        </tr>
                    @endforeach
                </x-data-table>
            @else
                <x-data-table
                    :headings="['Loan', 'Recipient', 'Amount', 'Status', 'Transaction', 'Result', 'Paid out']"
                    :is-empty="$mpesaRows->isEmpty()"
                    empty-title="No payouts"
                    empty-text="Payouts appear here once money out has been started for a loan."
                >
                    @foreach ($mpesaRows as $r)
                        <tr>
                            <td class="px-4 py-3 font-medium">{{ $r->loan_number ?? '—' }}</td>
                            <td class="px-4 py-3">{{ $r->recipient_phone }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $kes($r->amount) }}</td>
                            <td class="px-4 py-3"><x-status-badge :status="(string) $r->status" /></td>
                            <td class="px-4 py-3">{{ $r->transaction_id ?? '—' }}</td>
                            <td class="px-4 py-3">{{ $r->response_description ?? '—' }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $r->disbursed_at ? \Illuminate\Support\Carbon::parse($r->disbursed_at)->format('d M Y H:i') : '—' }}</td>
                        </tr>
                    @endforeach
                </x-data-table>
            @endif

            <x-pager :paginator="$mpesaRows" />
        @endif

        {{-- ================= STUCK PAYOUTS ================= --}}
        @if ($tab === 'payouts')
            <x-card>
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-sm font-semibold text-ink">B2C Payout Resolution Queue</h2>
                        <p class="mt-1 text-xs text-muted">
                            Disbursements in <span class="font-medium text-amber-700">initiated</span> status are waiting for Safaricom callback confirmation.
                            Double-send protection holds the loan until the payout either completes or is resolved here.
                        </p>
                    </div>
                    <span class="rounded-full bg-brand-50 px-3 py-1 text-xs font-semibold text-brand-700">
                        {{ $stuckCount }} pending
                    </span>
                </div>
            </x-card>

            <x-data-table
                :headings="['Loan', 'Borrower / Phone', 'Amount', 'Initiated (EAT)', 'Conversation IDs', 'Resolution Actions']"
                :is-empty="$stuckRows->isEmpty()"
                empty-title="No stuck payouts"
                empty-text="All B2C payouts are confirmed or resolved. There are no pending disbursements in initiated status."
            >
                @foreach ($stuckRows as $r)
                    <tr class="align-top">
                        <td class="px-4 py-3 font-medium">
                            <a href="{{ route('lender.loans.show', $r->loan_id) }}" class="text-brand-700 underline-offset-4 hover:underline">
                                {{ $r->loan_number ?? 'Loan #' . $r->loan_id }}
                            </a>
                        </td>
                        <td class="px-4 py-3 text-sm">
                            <p class="font-medium">{{ $r->loan?->borrower?->full_name ?? '—' }}</p>
                            <p class="text-xs tabular-nums text-muted">{{ $r->recipient_phone }}</p>
                        </td>
                        <td class="px-4 py-3 tabular-nums font-semibold">{{ $kes($r->amount) }}</td>
                        <td class="px-4 py-3 whitespace-nowrap text-xs text-muted">
                            {{ $r->created_at?->timezone('Africa/Nairobi')->format('d M Y H:i') }}
                            <span class="block text-3xs text-muted">({{ $r->created_at?->diffForHumans() }})</span>
                        </td>
                        <td class="px-4 py-3 text-xs font-mono text-muted">
                            <span title="Originator Conversation ID">{{ $r->originator_conversation_id ?? '—' }}</span>
                            @if ($r->conversation_id)
                                <span class="block text-3xs text-muted/70">{{ $r->conversation_id }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            @if ($canResolve)
                                <div class="space-y-2" x-data="{ mode: null }">
                                    <div class="flex items-center gap-2">
                                        <button type="button" x-on:click="mode = (mode === 'fail' ? null : 'fail')"
                                                class="rounded border border-rose-300 bg-rose-50 px-2 py-1 text-xs font-medium text-rose-800 hover:bg-rose-100">
                                            Mark Failed
                                        </button>
                                        <button type="button" x-on:click="mode = (mode === 'reconcile' ? null : 'reconcile')"
                                                class="rounded border border-emerald-300 bg-emerald-50 px-2 py-1 text-xs font-medium text-emerald-800 hover:bg-emerald-100">
                                            Reconcile
                                        </button>
                                    </div>

                                    {{-- Form: Mark Failed --}}
                                    <div x-show="mode === 'fail'" x-cloak class="rounded border border-line bg-paper p-3 text-xs">
                                        <form method="POST" action="{{ route('lender.finance.payouts.fail', $r->id) }}"
                                              x-on:submit="if (! confirm('Mark this payout as failed? This releases the double-send hold and allows finance to re-disburse.')) $event.preventDefault()">
                                            @csrf
                                            <label class="block font-medium text-ink">Reason for failure:</label>
                                            <input type="text" name="reason" placeholder="e.g. Confirmed unreceived / Safaricom timeout" required
                                                   class="mt-1 w-full rounded border border-line bg-white px-2 py-1 text-xs focus:border-brand-600 focus:outline-none">
                                            <div class="mt-2 flex justify-end gap-2">
                                                <button type="button" x-on:click="mode = null" class="text-muted hover:text-ink">Cancel</button>
                                                <button type="submit" class="rounded bg-rose-700 px-2.5 py-1 text-white hover:bg-rose-800">Confirm Failed</button>
                                            </div>
                                        </form>
                                    </div>

                                    {{-- Form: Reconcile Receipt --}}
                                    <div x-show="mode === 'reconcile'" x-cloak class="rounded border border-line bg-paper p-3 text-xs">
                                        <form method="POST" action="{{ route('lender.finance.payouts.reconcile', $r->id) }}"
                                              x-on:submit="if (! confirm('Confirm manual reconciliation with this M-Pesa receipt? The loan will be marked Disbursed.')) $event.preventDefault()">
                                            @csrf
                                            <label class="block font-medium text-ink">M-Pesa Receipt Code:</label>
                                            <input type="text" name="transaction_id" placeholder="e.g. QHD7823HG1" required
                                                   class="mt-1 w-full rounded border border-line bg-white px-2 py-1 font-mono uppercase text-xs focus:border-brand-600 focus:outline-none">
                                            <label class="mt-2 block font-medium text-ink">Reconciliation reason:</label>
                                            <input type="text" name="reason" placeholder="e.g. Verified on Safaricom Daraja Portal" required
                                                   class="mt-1 w-full rounded border border-line bg-white px-2 py-1 text-xs focus:border-brand-600 focus:outline-none">
                                            <div class="mt-2 flex justify-end gap-2">
                                                <button type="button" x-on:click="mode = null" class="text-muted hover:text-ink">Cancel</button>
                                                <button type="submit" class="rounded bg-emerald-700 px-2.5 py-1 text-white hover:bg-emerald-800">Confirm Reconciled</button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            @else
                                <span class="text-xs text-muted">Approver action required</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-data-table>

            <x-pager :paginator="$stuckRows" />
        @endif
    </div>
</x-layouts.lender>