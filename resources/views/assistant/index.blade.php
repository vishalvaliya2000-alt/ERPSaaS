@extends('layouts.app')

@section('title', 'AI Copilot & Natural Language Query')

@section('content')
<div class="max-w-4xl mx-auto space-y-6" x-data="assistantChatApp()">
    <!-- Obsidian Header -->
    <div class="bg-[#091315] text-white p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-neutral-800 shadow-xl flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div class="flex items-center gap-3.5">
            <div class="w-11 h-11 sm:w-12 sm:h-12 rounded-2xl bg-[#D7FF53] text-[#091315] font-black text-xl flex items-center justify-center shadow-md shrink-0">
                ⚡
            </div>
            <div>
                <h2 class="text-lg sm:text-xl font-black text-white font-display tracking-tight">
                    {{ $currentTenant->name ?? config('app.name', 'ERPSaaS') }} AI Assistant
                </h2>
                <p class="text-xs text-neutral-400">
                    Ask anything about your clients, open orders, overdue invoices, stock balances, or dispatch status.
                </p>
            </div>
        </div>

        <span class="text-xs font-bold text-[#D7FF53] bg-[#D7FF53]/10 px-3 py-1.5 rounded-full border border-[#D7FF53]/30 flex items-center gap-2 shrink-0 w-fit font-mono">
            <span class="w-2 h-2 rounded-full bg-[#D7FF53] animate-pulse"></span>
            Online
        </span>
    </div>

    <!-- Suggested Quick Prompts -->
    <div class="flex items-center gap-2 overflow-x-auto pb-1 text-xs touch-scroll">
        <span class="text-neutral-400 font-bold text-[11px] shrink-0 font-mono uppercase">Try asking:</span>
        <button type="button" @click="askQuery('What is the outstanding for Monk Foods?')"
            class="px-3.5 py-1.5 rounded-full bg-white hover:bg-[#F3FED4] text-neutral-800 font-bold border border-neutral-200/80 shadow-2xs shrink-0 cursor-pointer transition-colors">
            💳 Client Outstanding
        </button>
        <button type="button" @click="askQuery('Which shipments and LRs are in transit?')"
            class="px-3.5 py-1.5 rounded-full bg-white hover:bg-[#F3FED4] text-neutral-800 font-bold border border-neutral-200/80 shadow-2xs shrink-0 cursor-pointer transition-colors">
            🚚 Shipments In-Transit
        </button>
        <button type="button" @click="askQuery('What is our garlic stock available?')"
            class="px-3.5 py-1.5 rounded-full bg-white hover:bg-[#F3FED4] text-neutral-800 font-bold border border-neutral-200/80 shadow-2xs shrink-0 cursor-pointer transition-colors">
            📦 Garlic Inventory Stock
        </button>
        <button type="button" @click="askQuery('Who should I follow up with today?')"
            class="px-3.5 py-1.5 rounded-full bg-white hover:bg-[#F3FED4] text-neutral-800 font-bold border border-neutral-200/80 shadow-2xs shrink-0 cursor-pointer transition-colors">
            🎯 Today's Priority Follow-ups
        </button>
    </div>

    <!-- Chat Messages Container -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 sm:p-6 shadow-[0_2px_12px_rgba(0,0,0,0.02)] min-h-[420px] flex flex-col justify-between space-y-4">
        <div class="space-y-4 overflow-y-auto max-h-[500px] p-1 touch-scroll" x-ref="messagesBox">
            <!-- Initial Welcome Message -->
            <div class="flex items-start gap-3">
                <div class="w-8 h-8 rounded-xl bg-[#091315] text-[#D7FF53] font-bold text-xs flex items-center justify-center shrink-0 font-mono">
                    AI
                </div>
                <div class="bg-[#F5F6F8] border border-neutral-200/70 rounded-2xl p-4 text-xs text-neutral-800 space-y-2 max-w-xl">
                    <p class="font-bold text-neutral-900 font-display">
                        Good day {{ $currentUser?->first_name ?? 'there' }}, I am your {{ $currentTenant->name ?? config('app.name', 'ERPSaaS') }} AI Copilot.
                    </p>
                    <p class="text-neutral-600 leading-relaxed">
                        I query your isolated ERP workspace directly. Ask me to look up invoice payment balances, check pending dispatches on POs, inspect inventory stocks, or surface today's follow-up priorities.
                    </p>
                </div>
            </div>

            <!-- Dynamic Messages -->
            <template x-for="(msg, idx) in messages" :key="idx">
                <div :class="msg.role === 'user' ? 'flex justify-end' : 'flex items-start gap-3'">
                    <template x-if="msg.role === 'assistant'">
                        <div class="w-8 h-8 rounded-xl bg-[#091315] text-[#D7FF53] font-bold text-xs flex items-center justify-center shrink-0 font-mono">
                            AI
                        </div>
                    </template>

                    <div :class="msg.role === 'user' ? 'bg-[#091315] text-white rounded-2xl p-3.5 text-xs max-w-md shadow-xs' : 'bg-[#F3FED4]/45 border border-[#D7FF53] rounded-2xl p-4 text-xs text-neutral-900 space-y-2.5 max-w-xl shadow-xs'">
                        <div class="font-bold text-neutral-900 font-display" x-show="msg.title" x-text="msg.title"></div>
                        <p class="leading-relaxed" :class="msg.role === 'user' ? 'text-white' : 'text-neutral-700'" x-text="msg.text"></p>

                        <!-- Structured Details -->
                        <template x-if="msg.details">
                            <div class="p-3 bg-white rounded-xl border border-neutral-200/80 space-y-1 text-neutral-600 text-[11px]">
                                <template x-for="(val, key) in msg.details" :key="key">
                                    <div class="flex justify-between gap-2">
                                        <span class="font-bold text-neutral-700 font-mono" x-text="isNaN(key) ? key + ':' : '•'"></span>
                                        <span class="text-neutral-900 font-semibold text-right" x-text="val"></span>
                                    </div>
                                </template>
                            </div>
                        </template>

                        <!-- Action Button -->
                        <template x-if="msg.action_url">
                            <div class="pt-1">
                                <a :href="msg.action_url" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-[#091315] text-[#D7FF53] font-bold text-[11px] hover:bg-black transition-colors">
                                    <span x-text="msg.action_label || 'View in ERP'"></span>
                                    <span>→</span>
                                </a>
                            </div>
                        </template>
                    </div>
                </div>
            </template>

            <!-- Loading Spinner -->
            <div x-show="isLoading" x-cloak class="flex items-center gap-3 text-xs text-neutral-500">
                <div class="w-8 h-8 rounded-xl bg-[#091315] text-[#D7FF53] font-bold text-xs flex items-center justify-center shrink-0 font-mono">
                    AI
                </div>
                <div class="bg-[#F5F6F8] p-3.5 rounded-2xl border border-neutral-200/80 flex items-center gap-2.5">
                    <span class="vertix-submit-spinner text-[#091315]"></span>
                    <span class="font-mono text-[11px]">Querying {{ $currentTenant->name ?? config('app.name', 'ERPSaaS') }} Workspace...</span>
                </div>
            </div>
        </div>

        <!-- Input Bar -->
        <form @submit.prevent="sendMessage()" data-no-submit-guard class="flex items-center gap-2 pt-4 border-t border-neutral-100">
            <input
                type="text"
                x-model="inputQuery"
                placeholder="Ask e.g. What is the status of PO138? or How much garlic flakes are in stock?"
                class="flex-1 px-4 py-3 text-xs border border-neutral-200 rounded-full focus:ring-2 focus:ring-[#091315] outline-hidden font-medium bg-[#F5F6F8] focus:bg-white transition-colors"
                :disabled="isLoading"
            >
            <button
                type="submit"
                class="px-6 py-3 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#C8F043] shadow-2xs border border-[#C8F043] transition-all flex items-center gap-1.5 shrink-0 disabled:opacity-50 cursor-pointer"
                :disabled="isLoading || !inputQuery.trim()"
            >
                <span x-show="isLoading" x-cloak class="vertix-submit-spinner"></span>
                <span x-text="isLoading ? 'Thinking...' : 'Ask AI →'">Ask AI →</span>
            </button>
        </form>
    </div>
</div>

<script>
    function assistantChatApp() {
        return {
            inputQuery: '',
            isLoading: false,
            messages: [],
            askQuery(text) {
                this.inputQuery = text;
                this.sendMessage();
            },
            async sendMessage() {
                const query = this.inputQuery.trim();
                if (!query || this.isLoading) return;

                this.messages.push({
                    role: 'user',
                    text: query
                });
                this.inputQuery = '';
                this.isLoading = true;

                try {
                    const res = await fetch('{{ route("assistant.query") }}', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': '{{ csrf_token() }}',
                            'Accept': 'application/json'
                        },
                        body: JSON.stringify({ query })
                    });
                    const data = await res.json();
                    const url = typeof data.action_url === 'string' && data.action_url.startsWith('/') && !data.action_url.startsWith('//')
                        ? data.action_url
                        : null;

                    this.messages.push({
                        role: 'assistant',
                        title: data.title || null,
                        text: data.answer || 'Query processed.',
                        details: data.details || null,
                        action_url: url,
                        action_label: data.action_label || null
                    });
                } catch (e) {
                    this.messages.push({
                        role: 'assistant',
                        text: 'Sorry, I encountered an issue connecting to the workspace database.'
                    });
                } finally {
                    this.isLoading = false;
                    this.$nextTick(() => {
                        if (this.$refs.messagesBox) {
                            this.$refs.messagesBox.scrollTop = this.$refs.messagesBox.scrollHeight;
                        }
                    });
                }
            }
        }
    }
</script>
@endsection
