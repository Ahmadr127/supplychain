@props(['item', 'approvalRequest'])

@php
    // Load steps directly from database to ensure they're available
$itemSteps = $item->steps()
    ->with('approver')
    ->get();

$currentPendingStep = $item->getCurrentPendingStep();
$userId = auth()->id();
$masterItem = $item->masterItem;

// Separate steps by phase
$approvalPhaseSteps = $itemSteps->filter(fn($s) => ($s->step_phase ?? 'approval') === 'approval');
$releasePhaseSteps = $itemSteps->filter(fn($s) => ($s->step_phase ?? 'approval') === 'release');
$hasReleasePhase = $releasePhaseSteps->count() > 0;

// Check current phase of the item
$currentPhase = 'approval'; // default
if ($item->status === 'in_purchasing') {
    $currentPhase = 'purchasing';
} elseif ($item->status === 'in_release') {
    $currentPhase = 'release';
} elseif ($item->status === 'approved') {
    $currentPhase = 'completed';
}

// Is current step a release phase step?
$isReleaseStep = $currentPendingStep && ($currentPendingStep->step_phase ?? 'approval') === 'release';

// Check if any step is rejected - if yes, don't show approval form
    $hasRejectedStep = $itemSteps->contains('status', 'rejected');

    // Check if current step requires price input (based on required_action)
    $needsPriceInput = $currentPendingStep && 
                       $currentPendingStep->hasRequiredAction('input_price') && 
                       ($item->unit_price === null || $item->unit_price <= 0);

    // Check if current step requires CapEx selection
    $needsCapexSelection = $currentPendingStep && $currentPendingStep->hasRequiredAction('select_capex');

    // Check if current step requires FS upload (based on required_action)
    $requiresFsUpload = $currentPendingStep && $currentPendingStep->hasRequiredAction('verify_budget');
    
    // Debug logging jangan dihapus
    \Log::info('🔍 Workflow Step Check', [
        'item_id' => $item->id,
        'item_status' => $item->status,
        'current_phase' => $currentPhase,
        'has_release_phase' => $hasReleasePhase,
        'is_release_step' => $isReleaseStep,
        'current_step_number' => $currentPendingStep ? $currentPendingStep->step_number : 'NO_STEP',
        'current_step_name' => $currentPendingStep ? $currentPendingStep->step_name : 'NO_STEP',
        'step_phase' => $currentPendingStep ? ($currentPendingStep->step_phase ?? 'approval') : 'NO_STEP',
        'step_type' => $currentPendingStep ? ($currentPendingStep->step_type ?? 'approver') : 'NO_STEP',
        'scope_process' => $currentPendingStep ? $currentPendingStep->scope_process : 'NO_STEP',
        'required_action' => $currentPendingStep ? $currentPendingStep->required_action : 'NO_STEP',
    ]);
    
    $needsFsUpload = $requiresFsUpload;

    // Check if current step requires attachment upload (nullable — tidak wajib)
    // Fallback: If required_actions is missing but scope_process mentions "Lampiran", enable it.
    $needsAttachmentUpload = ($currentPendingStep && $currentPendingStep->needsAttachmentUpload()) || 
                             ($currentPendingStep && $currentPendingStep->scope_process && str_contains(strtolower($currentPendingStep->scope_process), 'lampiran'));
    

    // Load existing step attachments jika ada
    $existingStepAttachments = $currentPendingStep && $currentPendingStep->id
        ? $currentPendingStep->attachments()->get()
        : collect();
    // Check if current pending step is a PURCHASING phase step
    $isPurchasingStep = $currentPendingStep && ($currentPendingStep->step_phase === 'purchasing' || $currentPendingStep->step_type === 'purchasing');

    // Get PurchasingItem for release phase info AND for purchasing step redirect
    $purchasingItem = null;
    if ($isReleaseStep || $currentPhase === 'purchasing' || $isPurchasingStep) {
        $purchasingItem = \App\Models\PurchasingItem::where('approval_request_id', $approvalRequest->id)
            ->where('master_item_id', $item->master_item_id)
            ->first();
    }
    
    $tsCategories = \App\Models\TsCategory::where('is_active', true)->get();
@endphp


@if ($hasRejectedStep)
    <!-- Rejected Notice -->
    <div class="bg-red-50 border border-red-200 rounded-lg p-3">
        <div class="flex items-start gap-2">
            <i class="fas fa-exclamation-circle text-red-600 text-sm mt-0.5"></i>
            <div>
                <p class="text-xs font-semibold text-red-800">Item Ditolak</p>
                <p class="text-[10px] text-red-700 mt-1">
                    Salah satu step approval telah menolak item ini. Approval tidak dapat dilanjutkan.
                </p>
            </div>
        </div>
    </div>

@elseif($item->isWaitingForTs() && in_array($item->status, ['pending', 'on progress'], true))
    {{-- Menunggu Spesifikasi Technical Expert (hanya saat item masih di fase approval) --}}
    <div class="bg-amber-50 border border-amber-200 rounded-lg p-3 shadow-sm">
        <div class="flex items-start gap-2">
            <i class="fas fa-tools text-amber-600 text-sm mt-0.5"></i>
            <div class="flex-1 min-w-0">
                <h3 class="text-sm font-semibold text-amber-900">Menunggu Spesifikasi Technical Expert</h3>
                <p class="text-xs text-amber-800 mt-1">
                    Item ini membutuhkan saran/spesifikasi Technical Expert (TS). Proses approval ke step berikutnya
                    ditahan sampai TS mengisi spesifikasi.
                </p>
                @if($item->tsCategory)
                    <p class="text-[11px] text-amber-700 mt-1">
                        <i class="fas fa-tag mr-1"></i>Kategori TS: {{ $item->tsCategory->name }}
                    </p>
                @endif
                <p class="text-[11px] text-amber-700 mt-1">
                    <i class="fas fa-clock mr-1"></i>Status TS: Menunggu pengisian
                </p>
                @if(auth()->check() && auth()->user()->hasPermission('access_technical_support'))
                    <a href="{{ route('technical-support.show', $item->id) }}"
                       class="inline-flex items-center gap-1 mt-2 text-[11px] font-medium text-amber-900 underline hover:text-amber-700">
                        <i class="fas fa-arrow-right"></i> Buka Form Technical Expert
                    </a>
                @endif
            </div>
        </div>
    </div>

@elseif($isPurchasingStep)
    {{-- ===== PURCHASING PHASE: Redirect card, NO approval form here ===== --}}
    <div class="bg-amber-50 border border-amber-200 rounded-lg p-3 shadow-sm">
        <div class="flex items-center gap-2 mb-2">
            <i class="fas fa-shopping-cart text-amber-600"></i>
            <h3 class="text-sm font-semibold text-amber-900">Proses Purchasing</h3>
            <span class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-medium bg-amber-100 text-amber-800">
                Step {{ $currentPendingStep->step_number }}
            </span>
        </div>
        <div class="bg-white rounded-md p-2 mb-3 border border-amber-100">
            <p class="text-xs font-semibold text-gray-800">{{ $currentPendingStep->step_name }}</p>
            @if($currentPendingStep->scope_process)
                <p class="text-[10px] text-gray-500 mt-0.5">
                    <i class="fas fa-tasks mr-1"></i>{{ $currentPendingStep->scope_process }}
                </p>
            @endif
        </div>
        <p class="text-[11px] text-amber-800 mb-3">
            <i class="fas fa-info-circle mr-1"></i>
            Step ini diproses melalui modul <strong>Purchasing</strong>, bukan di halaman ini.
            Silakan buka halaman Purchasing untuk melanjutkan proses.
        </p>
        @if(auth()->check() && $purchasingItem)
            @if(auth()->user()->hasPermission('manage_vendor'))
                {{-- Manager Keuangan: langsung ke form pemilihan vendor --}}
                <a href="{{ route('purchasing.items.vendor', $purchasingItem) }}"
                   class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-amber-600 hover:bg-amber-700 text-white text-xs font-medium rounded-md transition-colors">
                    <i class="fas fa-arrow-right"></i> Pilih Vendor
                </a>
            @elseif(auth()->user()->hasPermission('process_purchasing_item') || auth()->user()->hasPermission('view_process_purchasing'))
                {{-- Tim Purchasing: ke halaman proses purchasing lengkap --}}
                <a href="{{ route('reports.approval-requests.process-purchasing', ['purchasing_item_id' => $purchasingItem->id]) }}"
                   class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-amber-600 hover:bg-amber-700 text-white text-xs font-medium rounded-md transition-colors">
                    <i class="fas fa-arrow-right"></i> Buka Modul Purchasing
                </a>
            @endif
        @elseif(auth()->check() && (auth()->user()->hasPermission('process_purchasing_item') || auth()->user()->hasPermission('view_process_purchasing')))
            {{-- Fallback jika purchasingItem belum ada --}}
            <a href="{{ route('reports.approval-requests') }}"
               class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-amber-600 hover:bg-amber-700 text-white text-xs font-medium rounded-md transition-colors">
                <i class="fas fa-arrow-right"></i> Buka Modul Purchasing
            </a>
        @endif
    </div>

@elseif($itemSteps->count() > 0 && $currentPendingStep && $currentPendingStep->canApprove($userId))
    {{-- Approval Action Card - Simple & Professional --}}
    <div class="bg-white border {{ $isReleaseStep ? 'border-purple-200' : 'border-gray-200' }} rounded-lg p-3 shadow-sm">
        {{-- Header based on phase --}}
        <div class="flex items-center justify-between mb-3">
            <h3 class="text-sm font-semibold {{ $isReleaseStep ? 'text-purple-900' : 'text-gray-900' }}">
                @if($isReleaseStep)
                    <i class="fas fa-paper-plane mr-1 text-purple-500"></i>Release Form
                @else
                    <i class="fas fa-check-circle mr-1 text-green-500"></i>Approval Form
                @endif
            </h3>
            <span class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-medium
                {{ $isReleaseStep ? 'bg-purple-100 text-purple-800' : 'bg-blue-100 text-blue-800' }}">
                Step {{ $currentPendingStep->step_number }}
            </span>
        </div>

        {{-- Current Step Info --}}
        <div class="bg-gray-50 rounded-md p-2 mb-3 border border-gray-100">
            <div class="flex items-start gap-2">
                <span class="inline-flex items-center justify-center w-5 h-5 rounded-full text-[10px] font-bold
                    {{ $isReleaseStep ? 'bg-purple-500 text-white' : 'bg-blue-500 text-white' }} flex-shrink-0">
                    {{ $currentPendingStep->step_number }}
                </span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold text-gray-900">{{ $currentPendingStep->step_name }}</p>
                    @if($currentPendingStep->scope_process)
                        <p class="text-[10px] text-gray-600 mt-0.5">
                            <i class="fas fa-tasks mr-1"></i>{{ $currentPendingStep->scope_process }}
                        </p>
                    @endif
                    @if($currentPendingStep->step_type && $currentPendingStep->step_type !== 'approver')
                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-medium mt-1
                            {{ $currentPendingStep->step_type === 'maker' ? 'bg-yellow-100 text-yellow-700' : '' }}
                            {{ $currentPendingStep->step_type === 'releaser' ? 'bg-purple-100 text-purple-700' : '' }}">
                            {{ ucfirst($currentPendingStep->step_type) }}
                        </span>
                    @endif
                </div>
            </div>
        </div>

        
        {{-- Hybrid Action Form --}}
        <div x-data="{
            action: 'approve',
            approveRoute: '{{ route('approval.items.approve', [$approvalRequest, $item]) }}',
            rejectRoute: '{{ route('approval.items.reject', [$approvalRequest, $item]) }}',
            pendingRoute: '{{ route('approval.items.setPending', [$approvalRequest, $item]) }}'
        }">
            <form :action="action === 'approve' ? approveRoute : (action === 'reject' ? rejectRoute : pendingRoute)"
                method="POST" enctype="multipart/form-data" class="space-y-3">
                @csrf

                {{-- Action Selector --}}
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Pilih Aksi</label>
                    <select x-model="action"
                        class="w-full text-sm border border-gray-300 rounded-md px-3 py-2 focus:border-blue-500 focus:ring-2 focus:ring-blue-200 transition-colors">
                        <option value="approve">{{ $isReleaseStep ? '✓ Release' : '✓ Approve' }}</option>
                        <option value="reject">✗ Reject</option>
                        <option value="pending">⟲ Set Pending</option>
                    </select>
                </div>

                <!-- Conditional Fields -->


                <!-- Manager Step: Price Input (Required) -->
                @if ($needsPriceInput)
                    <div x-show="action === 'approve'" x-transition x-data="{
                        priceSource: 'capex', // capex or manual
                        selectedCapexId: '',
                        capexItems: [],
                        isLoadingCapex: false,
                        selectedCapex: null,
                        unitPrice: 0,
                        quantity: {{ $item->quantity }},

                        get totalPrice() {
                            return (parseInt(this.unitPrice) || 0) * this.quantity;
                        },

                        get formattedUnitPrice() {
                            return this.unitPrice ? this.unitPrice.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.') : '';
                        },

                        get isBudgetInsufficient() {
                            if (!this.selectedCapex || this.priceSource !== 'capex') return false;
                            return this.totalPrice > this.selectedCapex.remaining_amount;
                        },
                        
                        async fetchCapex() {
                            this.isLoadingCapex = true;
                            try {
                                // Fetch active Capex items for requester's department
                                const response = await fetch('{{ route('capex.api.available-items', ['department_id' => $approvalRequest->requester->primaryDepartment()->first()->id ?? 0]) }}');
                                const data = await response.json();
                                this.capexItems = data.items || [];
                            } catch (e) {
                                console.error('Failed to fetch capex', e);
                            } finally {
                                this.isLoadingCapex = false;
                            }
                        },
                        
                        updateCapexInfo() {
                            this.selectedCapex = this.capexItems.find(i => i.id == this.selectedCapexId) || null;
                        },
                        
                        formatRupiah(amount) {
                            return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 0 }).format(amount);
                        }
                    }" x-init="fetchCapex()">
                        


                        {{-- Price Source Toggle --}}
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Sumber Anggaran</label>
                            <div class="flex space-x-4">
                                <label class="flex items-center cursor-pointer">
                                    <input type="radio" name="price_source_dummy" value="capex" x-model="priceSource" class="h-4 w-4 text-blue-600 focus:ring-blue-500 border-gray-300">
                                    <span class="ml-2 text-sm text-gray-700">Gunakan Capex</span>
                                </label>
                                <label class="flex items-center cursor-pointer">
                                    <input type="radio" name="price_source_dummy" value="manual" x-model="priceSource" class="h-4 w-4 text-blue-600 focus:ring-blue-500 border-gray-300">
                                    <span class="ml-2 text-sm text-gray-700">Non-Capex / Manual</span>
                                </label>
                            </div>
                        </div>

                        {{-- Option A: Capex Selection --}}
                        <div x-show="priceSource === 'capex'" class="space-y-3 bg-white p-3 rounded-lg border border-gray-200">
                            <div x-data="{
                                open: false,
                                search: '',
                                get filteredCapex() {
                                    if (this.search === '') return this.capexItems;
                                    return this.capexItems.filter(item => 
                                        (item.capex_id_number + ' - ' + item.item_name).toLowerCase().includes(this.search.toLowerCase())
                                    );
                                },
                                get selectedLabel() {
                                    const item = this.capexItems.find(i => i.id == this.selectedCapexId);
                                    return item ? (item.capex_id_number + ' - ' + item.item_name) : '-- Pilih Anggaran Capex --';
                                }
                            }" class="relative">
                                <label class="block text-xs font-medium text-gray-900 mb-1">
                                    Pilih Item Capex <span class="text-red-500">*</span>
                                </label>
                                
                                <!-- Hidden Input for Form Submission -->
                                <input type="hidden" name="capex_item_id" x-model="selectedCapexId">
                                
                                <!-- Trigger Button -->
                                <button type="button" @click="open = !open; if(open) $nextTick(() => $refs.searchInput.focus())"
                                    class="w-full text-left text-sm bg-white border border-black rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500 flex justify-between items-center shadow-sm">
                                    <span x-text="selectedLabel" :class="{'text-gray-500': !selectedCapexId, 'text-gray-900': selectedCapexId}"></span>
                                    <i class="fas fa-chevron-down text-gray-400 transition-transform duration-200" :class="{'transform rotate-180': open}"></i>
                                </button>
                            
                                <!-- Dropdown Menu -->
                                <div x-show="open" @click.away="open = false" style="display: none;"
                                    class="absolute z-20 mt-1 w-full bg-white border border-black rounded-md shadow-lg max-h-60 overflow-auto">
                                    
                                    <!-- Search Input -->
                                    <div class="sticky top-0 bg-white p-2 border-b border-gray-200">
                                        <input x-ref="searchInput" type="text" x-model="search" placeholder="Cari Capex..."
                                            class="w-full text-sm border border-gray-300 rounded px-2 py-1 focus:outline-none focus:border-blue-500">
                                    </div>
                            
                                    <!-- Options List -->
                                    <div class="py-1">
                                        <template x-for="capex in filteredCapex" :key="capex.id">
                                            <div @click="selectedCapexId = capex.id; updateCapexInfo(); open = false; search = ''"
                                                class="px-3 py-2 text-sm hover:bg-blue-50 cursor-pointer text-gray-900 border-b border-gray-50 last:border-0"
                                                :class="{'bg-blue-100 font-medium': selectedCapexId == capex.id}">
                                                <div class="flex justify-between items-center">
                                                    <span x-text="capex.capex_id_number + ' - ' + capex.item_name"></span>
                                                    <span x-show="selectedCapexId == capex.id" class="text-blue-600"><i class="fas fa-check"></i></span>
                                                </div>
                                                <div class="text-xs text-gray-500 flex justify-between mt-0.5">
                                                    <span x-text="'Budget: ' + formatRupiah(capex.budget_amount)"></span>
                                                    <span x-text="'Sisa: ' + formatRupiah(capex.remaining_amount)" :class="{'text-red-500': capex.remaining_amount < 0, 'text-green-600': capex.remaining_amount > 0}"></span>
                                                </div>
                                            </div>
                                        </template>
                                        <div x-show="filteredCapex.length === 0" class="px-3 py-2 text-sm text-gray-500 text-center">
                                            Tidak ada data ditemukan
                                        </div>
                                    </div>
                                </div>
                                <p x-show="isLoadingCapex" class="text-xs text-blue-500 mt-1"><i class="fas fa-spinner fa-spin"></i> Memuat data capex...</p>
                            </div>

                            {{-- Capex Info Card --}}
                            <div x-show="selectedCapex" class="bg-white p-2 rounded border border-blue-100 text-xs space-y-1">
                                <div class="flex justify-between">
                                    <span class="text-gray-600">Budget Awal:</span>
                                    <span class="font-medium" x-text="formatRupiah(selectedCapex?.budget_amount || 0)"></span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-600">Terpakai:</span>
                                    <span class="font-medium text-yellow-600" x-text="formatRupiah(selectedCapex?.used_amount || 0)"></span>
                                </div>
                                <div class="flex justify-between border-t border-gray-100 pt-1 mt-1">
                                    <span class="text-gray-600 font-semibold">Sisa:</span>
                                    <span class="font-bold" :class="selectedCapex?.remaining_amount <= 0 ? 'text-red-600' : 'text-green-600'" x-text="formatRupiah(selectedCapex?.remaining_amount || 0)"></span>
                                </div>
                            </div>
                            
                            {{-- Insufficient Budget Warning --}}
                            <div x-show="isBudgetInsufficient" x-transition class="mt-2 bg-red-50 border border-red-200 rounded-md p-2 flex items-start gap-2">
                                <i class="fas fa-exclamation-triangle text-red-600 text-xs mt-0.5"></i>
                                <div class="text-[10px] text-red-800">
                                    <strong>Peringatan:</strong> Nominal pengadaan (Rp <span x-text="totalPrice.toLocaleString('id-ID')"></span>) melebihi sisa budget Capex.
                                </div>
                            </div>
                            
                            <div class="flex items-start gap-2 text-blue-700 text-xs mt-2">
                                <i class="fas fa-info-circle mt-0.5"></i>
                                <p>Pengadaan ini akan dicatat menggunakan anggaran Capex yang dipilih.</p>
                            </div>
                        </div>

                        {{-- Option B: Manual Note --}}
                        <div x-show="priceSource === 'manual'" class="bg-gray-50 p-3 rounded-lg border border-gray-200 mb-3">
                            <div class="flex items-start gap-2 text-gray-700 text-xs">
                                <i class="fas fa-exclamation-circle mt-0.5"></i>
                                <p>Pengadaan ini <strong>TIDAK</strong> menggunakan anggaran Capex (Non-Budgeter/OpEx).</p>
                            </div>
                        </div>

                        {{-- Price Input (Always Visible but Context Aware) --}}
                        <div class="grid grid-cols-3 gap-3 mt-3">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1.5">
                                    Harga Satuan <span class="text-red-500">*</span>
                                </label>
                                <input type="text" name="unit_price" inputmode="numeric" placeholder="0"
                                    :value="formattedUnitPrice"
                                    @input="unitPrice = $event.target.value.replace(/\D/g, '')"
                                    :required="action === 'approve'"
                                    class="w-full text-sm border border-gray-300 rounded-md px-3 py-2 focus:border-blue-500 focus:ring-2 focus:ring-blue-200 transition-colors">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1.5">Jumlah</label>
                                <input type="number" name="quantity" step="0.01" x-model="quantity"
                                    class="w-full text-sm border border-gray-300 rounded-md px-3 py-2 focus:border-blue-500 focus:ring-2 focus:ring-blue-200 transition-colors">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1.5">Total</label>
                                <input type="text" :value="totalPrice.toLocaleString('id-ID')" readonly
                                    class="w-full text-sm border border-gray-200 rounded-md px-3 py-2 bg-gray-50 text-gray-900 font-semibold">
                            </div>
                        </div>

                        <script>
                            // Auto-calculate logic handled via x-model and getters in Alpine.js component above
                        </script>
                    </div>
                @endif

                <!-- Keuangan Step: FS Upload (Conditional) -->
                @if ($needsFsUpload)
                    <div x-show="action === 'approve'" x-transition>
                        <div class="bg-yellow-50 border border-yellow-200 rounded-md p-2 mb-2">
                            <div class="flex items-start gap-1">
                                <i class="fas fa-exclamation-triangle text-yellow-600 text-xs mt-0.5"></i>
                                <p class="text-[10px] text-yellow-800">
                                    <strong>Keuangan:</strong> Step ini membutuhkan upload dokumen FS.
                                </p>
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-gray-700 mb-1">
                                Upload Dokumen FS <span class="text-red-500">*</span>
                            </label>
                            <input type="file" name="fs_document" accept=".pdf"
                                :required="action === 'approve'"
                                class="w-full text-xs border-2 border-gray-300 rounded-md px-2.5 py-1.5 focus:border-yellow-500 focus:ring-1 focus:ring-yellow-200 transition-colors file:mr-2 file:py-1 file:px-3 file:rounded file:border-0 file:text-xs file:font-medium file:bg-yellow-600 file:text-white hover:file:bg-yellow-700">
                            <p class="text-[10px] text-gray-500 mt-1">Format: PDF (Max: 5MB)</p>
                        </div>
                    </div>
                @endif

                {{-- Upload Lampiran Pendukung (Nullable/Opsional) --}}
                @if ($needsAttachmentUpload)
                    <div x-show="action === 'approve'" x-transition class="space-y-2">
                        <div class="bg-blue-50 border border-blue-200 rounded-md p-2">
                            <div class="flex items-start gap-1">
                                <i class="fas fa-paperclip text-blue-600 text-xs mt-0.5"></i>
                                <p class="text-[10px] text-blue-800">
                                    <strong>Lampiran Pendukung:</strong> Upload dokumen pendukung jika diperlukan.
                                    <span class="italic text-blue-600">(Opsional — boleh dikosongkan)</span>
                                </p>
                            </div>
                        </div>

                        {{-- Existing attachments preview --}}
                        @if($existingStepAttachments->count())
                            <div class="bg-gray-50 rounded-md p-2 border border-gray-200">
                                <p class="text-xs font-medium text-gray-700 mb-1">
                                    <i class="fas fa-folder-open mr-1 text-gray-500"></i>Sudah Terlampir:
                                </p>
                                <div class="space-y-1">
                                    @foreach($existingStepAttachments as $att)
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="text-xs text-gray-700 truncate flex-1">
                                                <i class="fas fa-file text-blue-500 mr-1"></i>{{ $att->original_name }}
                                            </span>
                                            <span class="text-[10px] text-gray-400 shrink-0">{{ $att->formattedSize() }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        <div>
                            <label class="block text-xs font-medium text-gray-700 mb-1">
                                Tambah Lampiran
                                <span class="text-gray-400 text-[10px] font-normal">(PDF — maks 10MB/file)</span>
                            </label>
                            <input type="file" name="step_attachments[]" multiple
                                accept=".pdf"
                                class="w-full text-xs border-2 border-dashed border-blue-300 rounded-md px-2.5 py-2
                                       focus:border-blue-500 focus:ring-1 focus:ring-blue-200 transition-colors bg-blue-50
                                       file:mr-2 file:py-1 file:px-3 file:rounded file:border-0 file:text-xs
                                       file:font-medium file:bg-blue-600 file:text-white hover:file:bg-blue-700 cursor-pointer">
                        </div>
                    </div>
                @endif

                <!-- Technical Expert Selector -->
                @if($item->currentStepNeedsTs())
                <template x-if="action === 'approve'">
                    <div x-data="{ needsTs: {{ $item->needs_ts ? 'true' : 'false' }} }" class="space-y-2">
                        <div class="flex items-center gap-2">
                            <input type="checkbox" id="needs_ts_{{ $item->id }}" name="needs_ts" value="1" x-model="needsTs" class="h-4 w-4 text-blue-600 focus:ring-blue-500 border-gray-300 rounded">
                            <label for="needs_ts_{{ $item->id }}" class="text-sm font-medium text-gray-700">Butuh Bantuan Technical Expert</label>
                        </div>
                        
                        <div x-show="needsTs" x-transition class="bg-gray-50 p-3 rounded-md border border-gray-200">
                            <label class="block text-sm font-medium text-gray-700 mb-1.5">Pilih Kategori TS <span class="text-red-500">*</span></label>
                            <select name="ts_category_id" class="w-full text-sm border border-gray-300 rounded-md px-3 py-2 focus:border-blue-500 focus:ring-2 focus:ring-blue-200 transition-colors" :required="needsTs">
                                <option value="">-- Pilih Kategori --</option>
                                @foreach($tsCategories as $tsCat)
                                    <option value="{{ $tsCat->id }}" {{ $item->ts_category_id == $tsCat->id ? 'selected' : '' }}>{{ $tsCat->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </template>
                @endif

                <!-- Comments: only shown for approve -->
                <template x-if="action === 'approve'">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1.5">
                            Komentar <span class="text-gray-400 font-normal text-xs">(opsional)</span>
                        </label>
                        <textarea name="comments" rows="3"
                            placeholder="Tambahkan komentar jika diperlukan..."
                            class="w-full text-sm border border-gray-300 rounded-md px-3 py-2 focus:border-blue-500 focus:ring-2 focus:ring-blue-200 transition-colors resize-none"></textarea>
                    </div>
                </template>

                <!-- Reject Reason: single field for reject, maps to 'comments' -->
                <template x-if="action === 'reject'">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1.5">
                            Alasan Penolakan <span class="text-red-500">*</span>
                        </label>
                        <textarea name="comments" rows="3" placeholder="Jelaskan alasan penolakan..." required
                            class="w-full text-sm border border-gray-300 rounded-md px-3 py-2 focus:border-red-500 focus:ring-2 focus:ring-red-200 transition-colors resize-none"></textarea>
                    </div>
                </template>

                <!-- Reset Reason (only for pending) -->
                <template x-if="action === 'pending'">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1.5">
                            Alasan Reset <span class="text-red-500">*</span>
                        </label>
                        <textarea name="reason" rows="3" placeholder="Jelaskan alasan reset ke pending..." required
                            class="w-full text-sm border border-gray-300 rounded-md px-3 py-2 focus:border-yellow-500 focus:ring-2 focus:ring-yellow-200 transition-colors resize-none"></textarea>
                    </div>
                </template>

                <!-- Submit Button -->
                <button type="submit"
                    @if($isReleaseStep)
                    :onclick="action === 'approve' ? 'return confirm(\'Yakin melakukan release untuk item ini?\')' : (action === 'reject' ?
                        'return confirm(\'Yakin reject item ini?\')' :
                        'return confirm(\'Yakin reset item ke pending?\')')"
                    :class="action === 'approve' ?
                        'bg-purple-600 hover:bg-purple-700 focus:ring-purple-500' :
                        (action === 'reject' ? 'bg-red-600 hover:bg-red-700 focus:ring-red-500' :
                            'bg-yellow-600 hover:bg-yellow-700 focus:ring-yellow-500')"
                    @else
                    :onclick="action === 'approve' ? 'return confirm(\'Yakin approve item ini?\')' : (action === 'reject' ?
                        'return confirm(\'Yakin reject item ini?\')' :
                        'return confirm(\'Yakin reset item ke pending?\')')"
                    :class="action === 'approve' ?
                        'bg-green-600 hover:bg-green-700 focus:ring-green-500' :
                        (action === 'reject' ? 'bg-red-600 hover:bg-red-700 focus:ring-red-500' :
                            'bg-yellow-600 hover:bg-yellow-700 focus:ring-yellow-500')"
                    @endif
                    class="w-full text-white font-semibold py-2 px-3 rounded-md text-sm transition-all duration-200 shadow-sm hover:shadow-md focus:outline-none focus:ring-2 focus:ring-offset-1">
                    <span x-show="action === 'approve'">
                        @if($isReleaseStep)
                            <i class="fas fa-paper-plane mr-1.5"></i>Release
                        @else
                            <i class="fas fa-check mr-1.5"></i>Approve
                        @endif
                    </span>
                    <span x-show="action === 'reject'">
                        <i class="fas fa-times mr-1.5"></i>Reject
                    </span>
                    <span x-show="action === 'pending'">
                        <i class="fas fa-redo mr-1.5"></i>Set Pending
                    </span>
                </button>
            </form>
        </div>
    </div>

@endif
