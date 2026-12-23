@extends('layouts.app')

@section('title', 'Sample Dispatch & Courier Tracking')

@section('content')
<div class="space-y-6" x-data="samplesPageApp()">
    <!-- Header -->
    <div class="bg-white p-4 sm:p-6 lg:p-7 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)] flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 mb-1">
                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-[#F5F6F8] text-neutral-600 border border-neutral-200/80 font-mono uppercase tracking-wider">Quality &amp; Trials</span>
                <span class="text-xs text-neutral-300">·</span>
                <span class="text-xs text-neutral-500 font-medium">{{ $metrics['total'] ?? $samples->total() }} Dispatches</span>
            </div>
            <h2 class="text-2xl font-black text-neutral-900 tracking-tight font-display">Samples Evaluation &amp; Trial Lifecycle</h2>
            <p class="text-xs text-neutral-500 mt-1 max-w-2xl">
                Track client sample requests from dispatch to delivery, sensory trial feedback, internal remarks, and conversion to PO.
            </p>
        </div>

        <button
            @click="isNewSampleOpen = true"
            class="flex items-center gap-1.5 px-5 py-2.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-all cursor-pointer shrink-0 active:scale-95"
        >
            <span>+</span>
            <span>Dispatch New Sample</span>
        </button>
    </div>

    <!-- Summary Metrics -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-5 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Total Sample Dispatches</span>
            <p class="text-2xl font-black text-neutral-900 font-display mt-1">{{ number_format($metrics['total'] ?? $samples->total()) }}</p>
        </div>
        <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-5 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Active In Transit</span>
            <p class="text-2xl font-black text-amber-600 font-display mt-1">{{ number_format($metrics['in_transit'] ?? 0) }}</p>
        </div>
        <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-5 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Trial Approved</span>
            <p class="text-2xl font-black text-emerald-600 font-display mt-1">{{ number_format($metrics['approved'] ?? 0) }}</p>
        </div>
    </div>

    <!-- Search & Filter Bar -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 shadow-2xs">
        <form method="GET" action="{{ route('samples.index') }}" class="flex flex-col md:flex-row items-stretch md:items-center justify-between gap-3 text-xs">
            <div class="relative flex-1">
                <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-neutral-400">🔍</span>
                <input
                    type="text"
                    name="q"
                    value="{{ $search }}"
                    placeholder="Search by sample number, AWB, client name, product SKU, or remarks..."
                    class="w-full pl-9 pr-8 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-medium text-neutral-800 placeholder-neutral-400 focus:bg-white focus:ring-2 focus:ring-[#091315] focus:outline-hidden transition-all text-xs"
                >
                @if(!empty($search))
                    <a href="{{ route('samples.index', array_filter(['status' => $status !== 'ALL' ? $status : null])) }}"
                        class="absolute inset-y-0 right-0 pr-3 flex items-center text-neutral-400 hover:text-neutral-700">✕</a>
                @endif
            </div>

            <div class="flex items-center gap-2 flex-wrap">
                <select name="status" onchange="this.form.submit()"
                    class="px-3.5 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-bold text-neutral-700 text-xs focus:ring-2 focus:ring-[#091315] focus:outline-hidden cursor-pointer">
                    <option value="ALL" {{ $status === 'ALL' ? 'selected' : '' }}>Status: All Samples</option>
                    <option value="PREPARED" {{ $status === 'PREPARED' ? 'selected' : '' }}>Prepared</option>
                    <option value="DISPATCHED" {{ $status === 'DISPATCHED' ? 'selected' : '' }}>Dispatched</option>
                    <option value="IN_TRANSIT" {{ $status === 'IN_TRANSIT' ? 'selected' : '' }}>In Transit</option>
                    <option value="DELIVERED" {{ $status === 'DELIVERED' ? 'selected' : '' }}>Delivered</option>
                    <option value="APPROVED" {{ $status === 'APPROVED' ? 'selected' : '' }}>Approved</option>
                    <option value="REJECTED" {{ $status === 'REJECTED' ? 'selected' : '' }}>Rejected</option>
                </select>

                <button type="submit"
                    class="px-4 py-2.5 rounded-xl text-xs font-bold text-white bg-[#091315] hover:bg-black transition-all cursor-pointer">
                    Apply
                </button>

                @if(!empty($search) || ($status !== 'ALL' && !empty($status)))
                    <a href="{{ route('samples.index') }}"
                        class="px-3 py-2.5 rounded-xl text-xs font-semibold text-neutral-500 hover:text-neutral-800 hover:bg-neutral-100 transition-all">
                        Reset
                    </a>
                @endif
            </div>
        </form>
    </div>

    <!-- Samples Grid -->
    @if($samples->isEmpty())
        <div class="p-12 text-center bg-white rounded-2xl sm:rounded-3xl border border-dashed border-neutral-200 shadow-2xs space-y-3">
            <div class="w-14 h-14 rounded-3xl bg-[#F5F6F8] border border-neutral-200/80 text-neutral-500 flex items-center justify-center text-2xl mx-auto">
                🧪
            </div>
            <h3 class="text-base font-extrabold text-neutral-900 font-display">No Samples Found</h3>
            <p class="text-xs text-neutral-500 max-w-sm mx-auto">
                @if(!empty($search) || ($status !== 'ALL' && !empty($status)))
                    No samples match your search or status filter.
                @else
                    Dispatch your first commercial evaluation sample to track courier delivery and sensory trial outcomes.
                @endif
            </p>
            <button @click="isNewSampleOpen = true"
                class="px-5 py-2.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] cursor-pointer">
                + Dispatch New Sample
            </button>
        </div>
    @else
        <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
            @foreach($samples as $s)
                @php
                    $statusColors = [
                        'PREPARED' => 'bg-neutral-100 text-neutral-700 border-neutral-200',
                        'DISPATCHED' => 'bg-blue-50 text-blue-700 border-blue-200',
                        'IN_TRANSIT' => 'bg-amber-50 text-amber-800 border-amber-200',
                        'DELIVERED' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                        'APPROVED' => 'bg-emerald-100 text-emerald-900 border-emerald-300',
                        'REJECTED' => 'bg-rose-50 text-rose-700 border-rose-200',
                    ];
                    $color = $statusColors[$s->delivery_status] ?? 'bg-neutral-100 text-neutral-700 border-neutral-200';
                @endphp
                <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)] hover:shadow-md transition-all p-5 flex flex-col justify-between gap-4">
                    <div class="space-y-3">
                        <!-- Card Header -->
                        <div class="flex items-start justify-between gap-3 border-b border-neutral-100 pb-3">
                            <div class="space-y-1 min-w-0">
                                <div class="flex items-center gap-2 flex-wrap">
                                    <span class="font-mono text-xs font-black px-2 py-0.5 rounded-lg bg-[#091315] text-[#D7FF53]">
                                        {{ $s->sample_number }}
                                    </span>
                                    @if($s->product)
                                        <a href="{{ route('products.show', $s->product) }}"
                                            class="font-extrabold text-sm text-neutral-900 hover:underline font-display truncate">
                                            {{ $s->product->product_name }}
                                        </a>
                                    @else
                                        <span class="font-extrabold text-sm text-neutral-900 font-display">Product</span>
                                    @endif
                                </div>
                                @if($s->customer)
                                    <a href="{{ route('customers.show', $s->customer) }}"
                                        class="text-xs font-bold text-neutral-600 hover:text-neutral-900 hover:underline inline-block">
                                        🏢 {{ $s->customer->company_name }}
                                    </a>
                                @else
                                    <span class="text-xs font-bold text-neutral-500">Prospect Account</span>
                                @endif
                            </div>

                            <span class="text-[10px] font-bold px-2.5 py-1 rounded-full border uppercase shrink-0 {{ $color }}">
                                {{ str_replace('_', ' ', $s->delivery_status) }}
                            </span>
                        </div>

                        <!-- Sample Specifications Grid -->
                        <div class="grid grid-cols-2 gap-2.5 p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60 text-xs">
                            <div>
                                <span class="text-[10px] font-bold uppercase text-neutral-400 font-mono block">Quantity &amp; Batch</span>
                                <span class="font-bold text-neutral-900">{{ $s->quantity }} {{ $s->uom }} ({{ $s->batch_number ?: 'Standard' }})</span>
                            </div>
                            <div>
                                <span class="text-[10px] font-bold uppercase text-neutral-400 font-mono block">Courier &amp; AWB</span>
                                <span class="font-mono font-bold text-neutral-800">{{ $s->courier_provider ?: 'Courier' }}{{ $s->awb_number ? ': ' . $s->awb_number : '' }}</span>
                            </div>
                            <div>
                                <span class="text-[10px] font-bold uppercase text-neutral-400 font-mono block">Trial / Lab Status</span>
                                <span class="font-bold text-neutral-900">{{ $s->trial_status ?: 'Pending' }}</span>
                            </div>
                            <div>
                                <span class="text-[10px] font-bold uppercase text-neutral-400 font-mono block">Delivered On</span>
                                <span class="text-neutral-700 font-medium">{{ $s->delivered_at ? $s->delivered_at->format('d M Y') : 'In Transit' }}</span>
                            </div>
                        </div>

                        @if($s->remarks)
                            <div class="p-3 bg-neutral-50 rounded-2xl border border-neutral-200/60 text-xs text-neutral-800">
                                <span class="font-bold text-[10px] uppercase font-mono text-neutral-500 block">📝 Remarks</span>
                                <p class="text-neutral-800 mt-0.5 leading-relaxed">{{ $s->remarks }}</p>
                            </div>
                        @endif

                        @if($s->next_action)
                            <div class="p-3 bg-amber-50/80 rounded-2xl border border-amber-200/80 text-xs text-amber-950">
                                <span class="font-bold text-[10px] uppercase font-mono block mb-0.5">👉 Next Scheduled Action</span>
                                <span>{{ $s->next_action }}</span>
                            </div>
                        @endif

                        @if($s->customer_feedback)
                            <div class="p-3 bg-emerald-50/80 rounded-2xl border border-emerald-200/80 text-xs text-emerald-950">
                                <span class="font-bold text-[10px] uppercase font-mono block mb-0.5">✓ Evaluation Feedback</span>
                                <span>{{ $s->customer_feedback }}</span>
                            </div>
                        @endif
                    </div>

                    <!-- Footer Actions -->
                    <div class="flex items-center justify-between gap-2 flex-wrap pt-3 border-t border-neutral-100">
                        <div class="flex items-center gap-2">
                            <button
                                type="button"
                                @click="openFeedbackModal(@js(route('samples.status', $s)), @js($s->customer->company_name ?? 'Client'), @js($s->delivery_status ?: 'APPROVED'), @js($s->customer_feedback ?? ''), @js($s->remarks ?? ''), @js($s->trial_status ?? ''))"
                                class="px-3.5 py-1.5 rounded-full text-[11px] font-bold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] cursor-pointer transition-colors"
                            >
                                📝 Edit Feedback / Remarks
                            </button>

                            @if($s->customer && $s->customer->primary_phone)
                                <a
                                    href="https://wa.me/{{ preg_replace('/[^0-9]/', '', $s->customer->primary_phone) }}?text={{ urlencode('Hi ' . ($s->customer->primary_contact_person ?: 'Sir') . ', this is ' . ($currentUser?->first_name ?? 'our team') . ' from ' . ($currentTenant->name ?? config('app.name', 'ERPSaaS')) . '. Following up regarding your sample evaluation of ' . ($s->product?->product_name ?? 'product') . ($s->awb_number ? ' (AWB: ' . $s->awb_number . ')' : '') . '. Please share your feedback.') }}"
                                    target="_blank"
                                    class="px-3.5 py-1.5 rounded-full text-[11px] font-bold text-emerald-800 bg-emerald-50 hover:bg-emerald-100 border border-emerald-200 transition-colors"
                                >
                                    💬 WhatsApp
                                </a>
                            @endif
                        </div>

                        <form action="{{ route('samples.destroy', $s) }}" method="POST"
                            onsubmit="return confirm('Delete sample {{ addslashes($s->sample_number) }}?');">
                            @csrf
                            <button type="submit"
                                class="px-2.5 py-1.5 rounded-xl text-[11px] font-bold text-rose-600 hover:bg-rose-50 transition-colors cursor-pointer">
                                Delete
                            </button>
                        </form>
                    </div>
                </div>
            @endforeach
        </div>

        <x-pagination :paginator="$samples" label="samples" />
    @endif

    <!-- Dispatch Sample Modal -->
    <template x-teleport="body">
        <div x-show="isNewSampleOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isNewSampleOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-lg max-h-[92vh] overflow-hidden flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center font-bold text-sm">
                            🧪
                        </div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Dispatch Commercial Sample</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">Send sample with AWB &amp; internal remarks</p>
                        </div>
                    </div>
                    <button type="button" @click="isNewSampleOpen = false" class="text-neutral-400 hover:text-white cursor-pointer transition-colors p-1">✕</button>
                </div>
                <form action="{{ route('samples.store') }}" method="POST" class="p-4 sm:p-5 space-y-3 text-xs overflow-y-auto flex-1 touch-scroll">
                    @csrf
                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Customer / Recipient Account</label>
                        <select name="customer_id" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                            @foreach($customers as $c)
                                <option value="{{ $c->id }}">{{ $c->company_name }} ({{ $c->city }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Product Cut</label>
                            <select name="product_id" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                                @foreach($products as $p)
                                    <option value="{{ $p->id }}">{{ $p->product_name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Sample Quantity (KG)</label>
                            <input type="number" min="0.01" step="0.5" name="quantity" value="1.0" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Courier Partner</label>
                            <select name="courier_provider" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                <option value="DTDC" selected>DTDC Express</option>
                                <option value="Trackon">Trackon Courier</option>
                                <option value="BlueDart">Blue Dart</option>
                                <option value="Professional">Professional Courier</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">AWB / Consignment No.</label>
                            <input type="text" name="awb_number" placeholder="e.g. D49182799" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                    </div>
                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Remarks / Internal Notes</label>
                        <textarea name="remarks" rows="2" placeholder="e.g. Client requested 100-mesh fine powder sample with low pungency." class="w-full p-2.5 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden"></textarea>
                    </div>
                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Scheduled Next Action</label>
                        <input type="text" name="next_action" value="Follow up for sensory and solubility lab feedback" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                    </div>
                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isNewSampleOpen = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full transition-colors cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] transition-all cursor-pointer">Dispatch Sample</button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- Edit Feedback & Remarks Modal -->
    <template x-teleport="body">
        <div x-show="isFeedbackOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isFeedbackOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-lg max-h-[92vh] overflow-hidden flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center font-bold text-sm">
                            📝
                        </div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Update Evaluation Feedback &amp; Remarks</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono" x-text="currentClient ? ('Account: ' + currentClient) : 'Sensory lab outcome & approval'"></p>
                        </div>
                    </div>
                    <button type="button" @click="isFeedbackOpen = false" class="text-neutral-400 hover:text-white cursor-pointer transition-colors p-1">✕</button>
                </div>
                <form :action="feedbackActionUrl" method="POST" class="p-4 sm:p-5 space-y-3 text-xs overflow-y-auto flex-1 touch-scroll">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Delivery Status</label>
                            <select name="delivery_status" x-model="currentStatus" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                <option value="PREPARED">Prepared</option>
                                <option value="DISPATCHED">Dispatched</option>
                                <option value="IN_TRANSIT">In Transit</option>
                                <option value="DELIVERED">Delivered</option>
                                <option value="APPROVED">Approved (Trial Passed)</option>
                                <option value="REJECTED">Rejected (Specification Issue)</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Trial / Lab Status</label>
                            <input type="text" name="trial_status" x-model="currentTrialStatus" placeholder="e.g. In Trial, Passed, Pending"
                                class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                    </div>
                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Client Feedback &amp; Sensory Evaluation</label>
                        <textarea name="customer_feedback" x-model="currentFeedback" rows="2" placeholder="e.g. Good aroma, passed moisture and particle size check. Approved for bulk order." class="w-full p-2.5 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden"></textarea>
                    </div>
                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Remarks</label>
                        <textarea name="remarks" x-model="currentRemarks" rows="2" placeholder="Internal remarks..." class="w-full p-2.5 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden"></textarea>
                    </div>
                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isFeedbackOpen = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full transition-colors cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] transition-all cursor-pointer">Save Updates</button>
                    </div>
                </form>
            </div>
        </div>
    </template>
</div>

<script>
    function samplesPageApp() {
        return {
            isNewSampleOpen: false,
            isFeedbackOpen: false,
            feedbackActionUrl: '',
            currentClient: '',
            currentStatus: 'APPROVED',
            currentFeedback: '',
            currentRemarks: '',
            currentTrialStatus: '',
            openFeedbackModal(actionUrl, client, status, feedback, remarks, trialStatus) {
                this.feedbackActionUrl = actionUrl;
                this.currentClient = client || '';
                this.currentStatus = status || 'APPROVED';
                this.currentFeedback = feedback || '';
                this.currentRemarks = remarks || '';
                this.currentTrialStatus = trialStatus || '';
                this.isFeedbackOpen = true;
            }
        }
    }
</script>
@endsection
