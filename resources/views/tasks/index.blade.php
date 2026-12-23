@extends('layouts.app')

@section('title', 'Follow-up Tasks & Daily Activities')

@section('content')
<div class="space-y-6 pb-12" x-data="tasksPageApp()">
    <!-- 1. Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
        <div class="flex items-center gap-3">
            <div class="w-11 h-11 rounded-2xl bg-[#091315] text-[#D7FF53] flex items-center justify-center font-black text-base shrink-0 shadow-xs border border-neutral-800">
                ✓
            </div>
            <div>
                <h2 class="text-xl font-black text-neutral-900 font-display">Follow-up & Task Engine</h2>
                <p class="text-xs text-neutral-500 mt-0.5">
                    Every open record has a mandatory outcome and scheduled next action.
                </p>
            </div>
        </div>

        @can('create', \App\Models\FollowupTask::class)
            <button
                type="button"
                @click="isNewTaskOpen = true"
                class="px-5 py-2.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-all cursor-pointer shrink-0 active:scale-95"
            >
                + New Follow-up Task
            </button>
        @endcan
    </div>

    <!-- 2. KPI Strip -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white p-5 rounded-3xl border border-neutral-200/80 shadow-2xs">
            <span class="text-[10px] font-bold uppercase tracking-wider text-amber-600 font-mono block">Pending Tasks</span>
            <p class="text-2xl font-black text-neutral-900 font-display mt-1">{{ $pendingCount }}</p>
        </div>
        <div class="bg-white p-5 rounded-3xl border border-neutral-200/80 shadow-2xs">
            <span class="text-[10px] font-bold uppercase tracking-wider text-rose-600 font-mono block">Overdue Follow-ups</span>
            <p class="text-2xl font-black text-rose-600 font-display mt-1">{{ $overdueCount }}</p>
        </div>
        <div class="bg-white p-5 rounded-3xl border border-neutral-200/80 shadow-2xs">
            <span class="text-[10px] font-bold uppercase tracking-wider text-emerald-700 font-mono block">Completed Tasks</span>
            <p class="text-2xl font-black text-emerald-600 font-display mt-1">{{ $completedCount }}</p>
        </div>
    </div>

    <!-- 3. Search, Status & Priority Filter Bar -->
    <div class="bg-white p-4 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-2xs flex flex-col lg:flex-row lg:items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <div class="flex bg-[#F5F6F8] p-1 rounded-full border border-neutral-200/80">
                @foreach(['PENDING' => 'Pending', 'COMPLETED' => 'Completed', 'ALL' => 'All'] as $stKey => $stLabel)
                    <a href="{{ route('tasks.index', array_filter(['status' => $stKey, 'priority' => $priority !== 'ALL' ? $priority : null, 'q' => $search ?: null])) }}"
                       class="px-3.5 py-1.5 text-xs font-bold rounded-full transition-all {{ $status === $stKey ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'text-neutral-600 hover:text-neutral-900' }}">
                        {{ $stLabel }}
                    </a>
                @endforeach
            </div>

            <div class="flex bg-[#F5F6F8] p-1 rounded-full border border-neutral-200/80">
                @foreach(['ALL' => 'All Priorities', 'URGENT' => 'Urgent', 'HIGH' => 'High', 'MEDIUM' => 'Medium', 'LOW' => 'Low'] as $prKey => $prLabel)
                    <a href="{{ route('tasks.index', array_filter(['status' => $status, 'priority' => $prKey !== 'ALL' ? $prKey : null, 'q' => $search ?: null])) }}"
                       class="px-3 py-1.5 text-[11px] font-bold rounded-full transition-all {{ $priority === $prKey ? 'bg-white text-neutral-900 shadow-xs' : 'text-neutral-500 hover:text-neutral-900' }}">
                        {{ $prLabel }}
                    </a>
                @endforeach
            </div>
        </div>

        <form method="GET" action="{{ route('tasks.index') }}" class="flex items-center gap-2 w-full lg:max-w-sm">
            <input type="hidden" name="status" value="{{ $status }}">
            @if($priority !== 'ALL')
                <input type="hidden" name="priority" value="{{ $priority }}">
            @endif
            <div class="relative flex-1">
                <span class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-neutral-400 text-xs">🔍</span>
                <input
                    type="text"
                    name="q"
                    value="{{ $search }}"
                    placeholder="Search client, reason, next action..."
                    class="w-full pl-8 pr-7 py-2 rounded-full text-xs bg-[#F5F6F8] border border-neutral-200/80 focus:bg-white focus:outline-hidden focus:ring-2 focus:ring-[#091315]"
                >
                @if($search !== '')
                    <a href="{{ route('tasks.index', array_filter(['status' => $status, 'priority' => $priority !== 'ALL' ? $priority : null])) }}" class="absolute inset-y-0 right-0 pr-2.5 flex items-center text-neutral-400 hover:text-neutral-700 text-xs">✕</a>
                @endif
            </div>
            <button type="submit" class="px-4 py-2 rounded-full text-xs font-bold text-white bg-[#091315] hover:bg-black cursor-pointer shrink-0">
                Search
            </button>
        </form>
    </div>

    <!-- 4. Tasks Cards List (Zero Tables) -->
    <div class="space-y-3">
        @forelse($tasks as $t)
            @php
                $pBadge = getPriorityBadge($t->priority);
                $rel = formatRelativeDate($t->due_date);
                $customerName = $t->customer->company_name ?? $t->lead->company_name ?? 'General Task';
            @endphp
            <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 sm:p-5 shadow-[0_2px_12px_rgba(0,0,0,0.02)] flex flex-col md:flex-row md:items-center justify-between gap-4">
                <div class="space-y-2 flex-1">
                    <div class="flex items-center gap-2.5 flex-wrap">
                        @if($t->customer)
                            <a href="{{ route('customers.show', $t->customer) }}" class="font-black text-sm text-neutral-900 hover:underline font-display">
                                {{ $customerName }}
                            </a>
                        @else
                            <span class="font-black text-sm text-neutral-900 font-display">{{ $customerName }}</span>
                        @endif
                        <span class="text-[10px] font-bold px-2.5 py-0.5 rounded-full border font-mono {{ $pBadge['bg'] }}">
                            {{ $pBadge['label'] }}
                        </span>
                        <span class="text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-neutral-100 text-neutral-600 uppercase font-mono border border-neutral-200/70">
                            {{ str_replace('_', ' ', $t->type) }}
                        </span>
                    </div>

                    <p class="text-xs text-neutral-700 font-medium leading-relaxed">
                        <b>Reason / Context:</b> {{ $t->reason }}
                    </p>

                    <div class="p-3 bg-amber-50/70 rounded-2xl border border-amber-200/80 text-xs flex flex-col sm:flex-row sm:items-center justify-between gap-1.5">
                        <span class="text-amber-950 font-semibold">
                            👉 <b>Next Action:</b> {{ $t->next_action }}
                        </span>
                        <span class="text-[11px] font-bold font-mono shrink-0 {{ $rel['isOverdue'] ? 'text-rose-600' : 'text-amber-800' }}">
                            Due: {{ $rel['text'] }} ({{ $t->due_date?->format('d M') ?? '—' }})
                        </span>
                    </div>

                    @if($t->outcome_notes)
                        <div class="p-2.5 bg-emerald-50 rounded-xl border border-emerald-200/60 text-xs text-emerald-900">
                            <b>Outcome:</b> {{ $t->outcome_notes }}
                        </div>
                    @endif
                </div>

                @if($t->status === 'PENDING')
                    <div class="flex items-center gap-2 shrink-0 flex-wrap sm:flex-nowrap">
                        @if($t->customer && $t->customer->primary_phone)
                            <a
                                href="https://wa.me/{{ preg_replace('/[^0-9]/', '', $t->customer->primary_phone) }}?text={{ urlencode('Hi ' . ($t->customer->primary_contact_person ?: 'Sir') . ', this is ' . ($currentUser?->first_name ?? 'our team') . ' from ' . ($currentTenant->name ?? config('app.name', 'ERPSaaS')) . '. Following up regarding ' . $t->reason . '.') }}"
                                target="_blank"
                                class="px-3.5 py-2 rounded-full text-xs font-bold bg-emerald-50 text-emerald-700 hover:bg-emerald-100 border border-emerald-200"
                            >
                                💬 WhatsApp
                            </a>
                        @endif

                        @can('complete', $t)
                            <button
                                type="button"
                                @click="openCompleteModal(@js($t->public_id), @js($customerName), @js($t->reason))"
                                class="px-4 py-2 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs cursor-pointer"
                            >
                                ✓ Complete Task
                            </button>
                        @endcan
                    </div>
                @else
                    <span class="text-xs font-bold text-emerald-700 bg-emerald-50 px-3.5 py-1.5 rounded-full border border-emerald-200 font-mono shrink-0">
                        Completed on {{ $t->completed_at ? $t->completed_at->format('d M Y') : 'Recent' }}
                    </span>
                @endif
            </div>
        @empty
            <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-2xs">
                <x-empty-state
                    icon="✓"
                    title="No Follow-up Tasks Found"
                    description="Schedule a follow-up task linked to a customer or lead to keep your pipeline moving."
                    actionText="New Follow-up Task"
                    actionClick="isNewTaskOpen = true"
                />
            </div>
        @endforelse
    </div>

    <x-pagination :paginator="$tasks" label="follow-up tasks" />

    <!-- New Follow-up Task Modal -->
    <template x-teleport="body">
        <div x-show="isNewTaskOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isNewTaskOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-lg max-h-[92vh] overflow-hidden flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div>
                        <h3 class="font-extrabold text-sm font-display">Schedule New Follow-up Task</h3>
                        <p class="text-[11px] text-[#D7FF53] font-mono">Customer or Lead Action Reminder</p>
                    </div>
                    <button type="button" @click="isNewTaskOpen = false" class="text-neutral-400 hover:text-white cursor-pointer p-1">✕</button>
                </div>

                <form action="{{ route('tasks.store') }}" method="POST" class="p-4 sm:p-5 space-y-3.5 text-xs overflow-y-auto flex-1" x-data="vertixFormSubmit()" @submit="onSubmit($event)">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Customer (Optional)</label>
                            <select name="customer_id" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl">
                                <option value="">-- None --</option>
                                @foreach($customers as $c)
                                    <option value="{{ $c->public_id }}">{{ $c->company_name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Lead (Optional)</label>
                            <select name="lead_id" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl">
                                <option value="">-- None --</option>
                                @foreach($leads as $l)
                                    <option value="{{ $l->public_id }}">{{ $l->company_name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Task Type</label>
                            <select name="type" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl">
                                <option value="SALES_FOLLOWUP">Sales Follow-up</option>
                                <option value="PAYMENT_FOLLOWUP">Payment Follow-up</option>
                                <option value="LEAD_NURTURING">Lead Nurturing</option>
                                <option value="SAMPLE_FEEDBACK">Sample Feedback</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Priority</label>
                            <select name="priority" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl">
                                <option value="URGENT">Urgent</option>
                                <option value="HIGH" selected>High</option>
                                <option value="MEDIUM">Medium</option>
                                <option value="LOW">Low</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Due Date *</label>
                            <input type="date" name="due_date" value="{{ date('Y-m-d', strtotime('+1 day')) }}" class="w-full px-3 py-2 border border-neutral-200 rounded-xl" required>
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Reason / Context *</label>
                        <input type="text" name="reason" placeholder="e.g. Confirm PO dispatch schedule" class="w-full px-3 py-2 border border-neutral-200 rounded-xl" required>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Scheduled Next Action *</label>
                        <input type="text" name="next_action" placeholder="e.g. Call procurement manager" class="w-full px-3 py-2 border border-neutral-200 rounded-xl" required>
                    </div>

                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isNewTaskOpen = false" class="px-4 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" :disabled="isSubmitting" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full border border-[#c8f043] cursor-pointer disabled:opacity-60">
                            Save Task
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- Complete Task Modal -->
    <template x-teleport="body">
        <div x-show="isCompleteOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isCompleteOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-lg max-h-[92vh] overflow-hidden flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center font-bold text-sm">
                            ✓
                        </div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Complete Task & Schedule Next Step</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">Log Outcome & Pipeline Continuity</p>
                        </div>
                    </div>
                    <button type="button" @click="isCompleteOpen = false" class="text-neutral-400 hover:text-white cursor-pointer transition-colors p-1">✕</button>
                </div>

                <form :action="'/tasks/' + currentTaskPublicId + '/complete'" method="POST" class="p-4 sm:p-5 space-y-4 overflow-y-auto flex-1 touch-scroll" x-data="vertixFormSubmit()" @submit="onSubmit($event)">
                    @csrf
                    <div class="p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 text-xs text-neutral-800">
                        <span class="font-bold block mb-0.5 text-neutral-900" x-text="currentCustomerName"></span>
                        <span class="text-neutral-600" x-text="currentTaskReason"></span>
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-neutral-700 mb-1">What happened? (Outcome notes) *</label>
                        <textarea name="outcome_notes" rows="3" placeholder="e.g. Spoke with client. Samples approved for test batch." class="w-full p-2.5 text-xs border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required></textarea>
                    </div>

                    <div class="pt-3 border-t border-neutral-100" x-data="{ sched: true }">
                        <div class="flex items-center justify-between mb-2">
                            <span class="text-xs font-bold text-neutral-800">Schedule Next Action (Mandatory Rule)</span>
                            <input type="checkbox" name="needs_next_action" value="1" x-model="sched" class="rounded accent-[#091315]">
                        </div>
                        <div x-show="sched" class="space-y-3 p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 text-xs">
                            <div>
                                <label class="block font-bold text-neutral-700 mb-1">Next Action</label>
                                <input type="text" name="next_action" placeholder="e.g. Send proforma quotation" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                            </div>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label class="block font-bold text-neutral-700 mb-1">Due Date</label>
                                    <input type="date" name="next_due_date" value="{{ date('Y-m-d', strtotime('+3 days')) }}" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                </div>
                                <div>
                                    <label class="block font-bold text-neutral-700 mb-1">Priority</label>
                                    <select name="priority" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                        <option value="URGENT">🔴 Urgent</option>
                                        <option value="HIGH" selected>🟠 High</option>
                                        <option value="MEDIUM">🟡 Medium</option>
                                        <option value="LOW">⚪ Low</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isCompleteOpen = false" class="px-5 py-2 text-xs font-bold text-neutral-600 hover:bg-neutral-100 rounded-full transition-colors cursor-pointer">Cancel</button>
                        <button type="submit" :disabled="isSubmitting" class="px-5 py-2 text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] transition-all cursor-pointer disabled:opacity-60">Complete & Save</button>
                    </div>
                </form>
            </div>
        </div>
    </template>
</div>

<script>
    function tasksPageApp() {
        return {
            isNewTaskOpen: {{ $errors->any() ? 'true' : 'false' }},
            isCompleteOpen: false,
            currentTaskPublicId: '',
            currentCustomerName: '',
            currentTaskReason: '',
            openCompleteModal(publicId, name, reason) {
                this.currentTaskPublicId = publicId;
                this.currentCustomerName = name;
                this.currentTaskReason = reason;
                this.isCompleteOpen = true;
            }
        }
    }
</script>
@endsection
