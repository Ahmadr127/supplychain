<?php

namespace App\Http\Controllers;

use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestItem;
use App\Models\ApprovalItemStep;
use App\Models\PurchasingItem;
use App\Models\CapexItem;
use App\Services\CapexAllocationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class ApprovalItemApprovalController extends Controller
{
    /**
     * Approve a specific item at current pending step
     */
    public function approve(Request $request, ApprovalRequest $approvalRequest, ApprovalRequestItem $item)
    {
        Log::info('🟦 ========== APPROVAL PROCESS STARTED ==========');
        Log::info('🟦 Request ID: ' . $approvalRequest->id);
        Log::info('🟦 Item ID: ' . $item->id);
        Log::info('🟦 User ID: ' . auth()->id());
        Log::info('🟦 User Name: ' . auth()->user()->name);
        
        // Get current pending step for validation
        $currentStep = $item->getCurrentPendingStep();
        
        if ($currentStep) {
            Log::info('🟨 Current Pending Step Found:');
            Log::info('🟨   - Step Number: ' . $currentStep->step_number);
            Log::info('🟨   - Step Name: ' . $currentStep->step_name);
            Log::info('🟨   - Step Status BEFORE: ' . $currentStep->status);
            Log::info('🟨   - Approver Type: ' . $currentStep->approver_type);
        } else {
            Log::warning('🟥 No pending step found for this item!');
        }

        // Item yang masih menunggu pengisian TS belum boleh lanjut ke step berikutnya.
        if ($item->isWaitingForTs()) {
            Log::info('⏸️ Approve ditolak: item masih menunggu pengisian Technical Support', [
                'item_id' => $item->id,
                'user_id' => auth()->id(),
            ]);

            return back()->withErrors([
                'error' => 'Item masih menunggu pengisian spesifikasi Technical Expert (TS). Proses ke step berikutnya belum dapat dilakukan sampai TS selesai.',
            ]);
        }

        $rules = [
            'comments' => 'nullable|string|max:1000',
            'step_attachments' => 'nullable|array',
            'step_attachments.*' => 'file|mimes:pdf|max:10240', // 10MB per file
            'needs_ts' => 'nullable|boolean',
            'ts_category_id' => 'required_with:needs_ts|nullable|exists:ts_categories,id',
        ];
        
        // Step with required_action 'input_price': require price input if not set
        if ($currentStep && $currentStep->required_action == 'input_price') {
            if ($item->unit_price === null || $item->unit_price <= 0) {
                $rules['unit_price'] = 'required|string|min:1';
            } else {
                $rules['unit_price'] = 'nullable|string';
            }
            $rules['quantity'] = 'required|numeric|min:0.01';
            Log::info('🟨 Step requires price and quantity input (required_action: input_price)');
        }
        
        // Step with required_action 'verify_budget': FS upload is always required.
        if ($currentStep && $currentStep->required_action == 'verify_budget') {
            $rules['fs_document'] = 'required|file|mimes:pdf|max:5120';
            Log::info('🟨 FS Document upload required for verify_budget step');
        }
        
        $validated = $request->validate($rules);
        Log::info('🟩 Validation passed');
        
        // Additional validation for price input
        if (isset($validated['unit_price'])) {
            $cleanPrice = (float) str_replace('.', '', $validated['unit_price']);
            if ($cleanPrice <= 0) {
                Log::error('🟥 Price validation failed: price <= 0');
                return back()->withErrors(['unit_price' => 'Harga harus lebih dari 0'])->withInput();
            }
            Log::info('🟩 Price validated: Rp ' . number_format($cleanPrice, 0, ',', '.'));
        }

        try {
            DB::beginTransaction();
            Log::info('🟦 Database transaction started');

            // Get current pending step for this item
            $currentStep = $item->getCurrentPendingStep();

            if (!$currentStep) {
                return back()->withErrors(['error' => 'Tidak ada step yang perlu di-approve untuk item ini.']);
            }

            // Check authorization
            if (!$currentStep->canApprove(auth()->id())) {
                Log::error('🟥 Authorization failed: User cannot approve this step');
                return back()->withErrors(['error' => 'Anda tidak memiliki akses untuk approve item ini.']);
            }
            Log::info('🟩 Authorization passed');
            
            // Manager step: Save price input (based on required_action)
            if ($currentStep->required_action == 'input_price') {


                $unitPrice = 0;
                $capexItemId = null;

                // Check price source: Capex or Manual
                if ($request->has('capex_item_id') && $request->capex_item_id) {
                    // Option A: From Capex
                    $capexItemId = $request->capex_item_id;
                    $capexItem = CapexItem::findOrFail($capexItemId);

                    if ($request->has('unit_price')) {
                        $unitPrice = (float) str_replace('.', '', $request->unit_price);
                    }

                    Log::info('🟦 Selected Capex Item: ' . $capexItemId);
                } else {
                    // Option B: Manual Input (Non-Capex)
                    if ($request->has('unit_price')) {
                        $unitPrice = (float) str_replace('.', '', $request->unit_price);
                    }
                }

                if ($unitPrice <= 0) {
                    DB::rollBack();
                    Log::error('🟥 Price <= 0, rolling back transaction');
                    return back()->withErrors(['unit_price' => 'Harga harus lebih dari 0'])->withInput();
                }

                // User request: Don't block approval even if capex budget is insufficient
                if ($capexItemId) {
                    $capexItem = $capexItem ?? CapexItem::findOrFail($capexItemId);
                    $newQuantity = (float) ($request->quantity ?? $item->quantity);
                    $totalForCapex = $newQuantity * $unitPrice;
                    $allocationService = app(CapexAllocationService::class);
                    
                    if (!$allocationService->hasSufficientBudget($capexItem, $totalForCapex)) {
                        $available = $allocationService->getAvailableBudget($capexItem);
                        Log::warning('⚠️ Budget CapEx tidak mencukupi, but proceeding per user request', [
                            'capex_item_id' => $capexItemId,
                            'requested'     => $totalForCapex,
                            'available'     => $available,
                        ]);
                        // We proceed without returning error
                    }
                }

                Log::info('🟦 Updating item with price, quantity and capex...');
                $newQuantity = (float) ($request->quantity ?? $item->quantity);
                $item->update([
                    'unit_price'         => $unitPrice,
                    'quantity'           => $newQuantity,
                    'total_price'        => $newQuantity * $unitPrice,
                    'capex_item_id'      => $capexItemId,
                    'approved_price_by'  => auth()->id(),
                    'approved_price_at'  => now(),
                ]);

                // Reserve budget CapEx
                if ($capexItemId) {
                    $allocationService = app(CapexAllocationService::class);
                    $item->refresh();
                    $reserved = $allocationService->reserve(
                        CapexItem::find($capexItemId),
                        $item,
                        (float) $item->total_price,
                        auth()->id()
                    );
                    if (!$reserved) {
                        Log::warning('⚠️ Gagal reserve budget CapEx (mungkin race condition)', [
                            'capex_item_id' => $capexItemId,
                        ]);
                    }
                }
                
                Log::info('🟩 Manager approved with price:', [
                    'item_id' => $item->id,
                    'unit_price' => $unitPrice,
                    'capex_item_id' => $capexItemId,
                    'total_price' => $item->quantity * $unitPrice,
                ]);


            }
            
            // Save FS document if step requires budget verification
            if ($currentStep->required_action == 'verify_budget' && $request->hasFile('fs_document')) {
                Log::info('🟦 Uploading FS document for budget verification...');
                $fsPath = $request->file('fs_document')->store('fs_documents', 'public');
                $item->update(['fs_document' => $fsPath]);
                
                Log::info('🟩 FS document uploaded:', [
                    'item_id' => $item->id,
                    'fs_document' => $fsPath,
                    'step_name' => $currentStep->step_name,
                ]);
            }

            // Save step attachments if any
            if ($request->hasFile('step_attachments')) {
                Log::info('🟦 Uploading step attachments via AttachmentService...');
                app(\App\Services\AttachmentService::class)->storeStepAttachments(
                    $currentStep,
                    $request->file('step_attachments')
                );
                Log::info('🟩 Step attachments processed');
            }

            // Update Technical Support info hanya untuk step yang memang needs_ts.
            // Step lain tidak boleh menghapus kebutuhan TS yang sudah diset sebelumnya.
            if ($currentStep && $item->stepNeedsTs($currentStep->step_number)) {
                $needsTs = $request->has('needs_ts');
                $item->update([
                    'needs_ts' => $needsTs,
                    'ts_category_id' => $needsTs ? $request->ts_category_id : null,
                    'ts_status' => $needsTs ? 'pending' : null,
                ]);
                Log::info('🟦 TS Info updated', [
                    'needs_ts' => $needsTs,
                    'ts_category_id' => $needsTs ? $request->ts_category_id : null
                ]);
            }

            // Mark current step as approved
            Log::info('🟦 Updating step status to approved...');
            Log::info('🟦 Step ID: ' . $currentStep->id);
            Log::info('🟦 Step Status BEFORE update: ' . $currentStep->status);
            Log::info('🟦 Comments from request: ' . ($request->comments ?? 'NULL'));
            Log::info('🟦 All request data: ', $request->all());
            
            $currentStep->update([
                'status' => 'approved',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
                'comments' => $request->comments,
            ]);
            
            // Refresh model to get updated data
            $currentStep->refresh();
            
            Log::info('🟩 Step status AFTER update: ' . $currentStep->status);
            Log::info('🟩 Step approved_by: ' . $currentStep->approved_by);
            Log::info('🟩 Step approved_at: ' . $currentStep->approved_at);

            Log::info('🟩 Item step approved successfully', [
                'item_id' => $item->id,
                'step_number' => $currentStep->step_number,
                'step_name' => $currentStep->step_name,
                'approver_id' => auth()->id(),
            ]);

            // Re-evaluate workflow based on new price (if applicable)
            // Must be done AFTER approval to ensure current step is marked approved and not deleted
            
            Log::info('🔍 Checking if workflow re-evaluation is needed', [
                'step_id' => $currentStep->id,
                'required_action' => $currentStep->required_action,
                'item_total_price' => $item->total_price
            ]);

            if ($currentStep->required_action == 'input_price') {
                Log::info('🚀 Triggering workflow re-evaluation...');
                try {
                    $workflowService = app(\App\Services\WorkflowService::class);
                    $workflowService->reevaluateWorkflow($item);
                    // IMPORTANT:
                    // Re-evaluation may regenerate steps (and can change step_number),
                    // so don't blindly refresh (it can throw "No query results..." if row moved/deleted).
                    // Re-fetch safely instead.
                    try {
                        $refetched = ApprovalItemStep::find($currentStep->id);
                        if ($refetched) {
                            $currentStep = $refetched;
                        } else {
                            $currentStep = ApprovalItemStep::where('approval_request_id', $approvalRequest->id)
                                ->where('approval_request_item_id', $item->id)
                                ->where('status', 'approved')
                                ->orderBy('step_number', 'desc')
                                ->first() ?? $currentStep;
                        }
                    } catch (ModelNotFoundException $e) {
                        // Keep using the in-memory $currentStep; flow below uses step_number primarily.
                        Log::warning('⚠️ Step refresh skipped after workflow re-evaluation', [
                            'step_id' => $currentStep->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                } catch (\Exception $e) {
                    Log::error('❌ Workflow re-evaluation failed', ['error' => $e->getMessage()]);
                    throw $e; // Re-throw to rollback transaction
                }
            } else {
                Log::info('⏭️ Skipping workflow re-evaluation (action not input_price)');
            }

            // Jika item membutuhkan Technical Support (TS) yang belum diisi,
            // jangan lanjut ke step berikutnya. Step saat ini tetap approved,
            // item ditahan di fase approval sampai TS menyimpan spesifikasi.
            if ($item->isWaitingForTs()) {
                $item->update(['status' => 'on progress']);

                Log::info('⏸️ Approval ditahan menunggu pengisian Technical Support', [
                    'item_id'        => $item->id,
                    'step_number'    => $currentStep->step_number,
                    'ts_category_id' => $item->ts_category_id,
                    'ts_status'      => $item->ts_status,
                ]);

                DB::commit();

                return redirect()->route('approval-items.show', $item->id)
                    ->with('success', 'Step berhasil di-approve. Item menunggu pengisian spesifikasi Technical Expert (TS) sebelum dapat dilanjutkan ke step berikutnya.');
            }
            
            // Determine if current step is in release phase
            $isReleasePhase = ($currentStep->step_phase ?? 'approval') === 'release';
            
            if ($isReleasePhase) {
                // RELEASE PHASE: Check for next release step
                Log::info('🟦 Current step is RELEASE PHASE - checking for next release steps...');
                
                $nextReleaseStep = ApprovalItemStep::where('approval_request_id', $approvalRequest->id)
                    ->where('approval_request_item_id', $item->id)
                    ->where('step_number', '>', $currentStep->step_number)
                    ->where('step_phase', 'release')
                    ->whereIn('status', ['pending', 'pending_purchase'])
                    ->orderBy('step_number')
                    ->first();

                if (!$nextReleaseStep) {
                    // All RELEASE steps complete - Item is FULLY APPROVED!
                    Log::info('🟩 All release steps complete - item FULLY APPROVED!');
                    Log::info('🟦 Item status BEFORE: ' . $item->status);
                    
                    $item->update([
                        'status'      => 'approved',
                        'approved_by' => auth()->id(),
                        'approved_at' => now(),
                    ]);
                    $item->refresh();

                    // Confirm CapEx allocation (pending → used)
                    if ($item->capex_item_id) {
                        app(CapexAllocationService::class)->confirmAllocation($item);
                        Log::info('🟩 CapEx allocation confirmed', ['capex_item_id' => $item->capex_item_id]);
                    }
                    
                } else {
                    // Activate next release step
                    Log::info('🟨 Next release step found: Step ' . $nextReleaseStep->step_number . ' - ' . $nextReleaseStep->step_name);
                    
                    // If next step is pending_purchase, activate it
                    if ($nextReleaseStep->status === 'pending_purchase') {
                        $nextReleaseStep->update(['status' => 'pending']);
                        Log::info('🟩 Next release step activated');
                    }
                    
                    $item->update(['status' => 'in_release']);
                    $item->refresh();
                    Log::info('🟩 Item status: ' . $item->status);
                }
                
            } else {
                // APPROVAL PHASE: Ambil step berikutnya berdasarkan urutan step_number.
                // Keputusan diambil dari phase step tersebut — bukan dengan menyaring
                // phase di query (yang menyebabkan purchasing steps terlewati).
                Log::info('🟦 Current step is APPROVAL PHASE - finding next step by order...');

                $nextStep = ApprovalItemStep::where('approval_request_id', $approvalRequest->id)
                    ->where('approval_request_item_id', $item->id)
                    ->where('step_number', '>', $currentStep->step_number)
                    ->whereNotIn('status', ['approved', 'skipped'])
                    ->orderBy('step_number')
                    ->first();

                if (!$nextStep) {
                    // Tidak ada step tersisa → item fully approved
                    Log::info('🟩 No more steps - marking item as fully approved');
                    $item->update([
                        'status'      => 'approved',
                        'approved_by' => auth()->id(),
                        'approved_at' => now(),
                    ]);
                    $item->refresh();

                    if ($item->capex_item_id) {
                        app(CapexAllocationService::class)->confirmAllocation($item);
                        Log::info('🟩 CapEx allocation confirmed', ['capex_item_id' => $item->capex_item_id]);
                    }

                    $this->createPurchasingItem($item);
                    Log::info('🟩 Item fully approved', ['item_id' => $item->id]);

                } elseif (in_array($nextStep->step_phase, ['purchasing', 'release'])) {
                    // Step berikutnya adalah purchasing/release → masuk fase purchasing
                    Log::info('🟨 Next step is purchasing/release phase - item entering in_purchasing');
                    $item->update(['status' => 'in_purchasing']);
                    $item->refresh();

                    $this->createPurchasingItem($item);
                    
                    // Notify purchasing staff that a new item needs processing
                    app(\App\Services\NotificationService::class)->notifyPurchasingStaff($item);
                    
                    Log::info('🟩 Item status: ' . $item->status . ' | PI created & notified', ['item_id' => $item->id]);

                } else {
                    // Step berikutnya adalah approval → lanjut proses approval
                    Log::info('🟨 Next step is approval: #' . $nextStep->step_number . ' ' . $nextStep->step_name);
                    $item->update(['status' => 'on progress']);
                    $item->refresh();

                    app(\App\Services\NotificationService::class)->notifyApprovers($approvalRequest);
                    Log::info('🟩 Item stays on progress, next approver notified');
                }
            }

            // Aggregate request status
            Log::info('🟦 Aggregating request status...');
            $approvalRequest->refreshStatus();
            
            $approvalRequest->refresh();
            Log::info('🟩 Request status: ' . $approvalRequest->status);

            if ($approvalRequest->status === 'approved') {
                app(\App\Services\NotificationService::class)->notifyRequesterApproved($approvalRequest);
            }

            DB::commit();
            Log::info('🟩 Database transaction committed');
            Log::info('🟩 ========== APPROVAL PROCESS COMPLETED ==========');

            // Redirect to same page with item_id to keep viewing single item
            return redirect()->route('approval-items.show', $item->id)
                ->with('success', 'Item berhasil di-approve!');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('🟥 ========== APPROVAL PROCESS FAILED ==========');
            Log::error('🟥 Item approval failed', [
                'item_id' => $item->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return back()->withErrors(['error' => 'Gagal approve item: ' . $e->getMessage()]);
        }
    }

    /**
     * Reject a specific item at current pending step
     */
    public function reject(Request $request, ApprovalRequest $approvalRequest, ApprovalRequestItem $item)
    {
        $request->validate([
            'comments' => 'required|string|max:1000',
        ]);

        try {
            DB::beginTransaction();

            // Get current pending step
            $currentStep = $item->getCurrentPendingStep();

            if (!$currentStep) {
                return back()->withErrors(['error' => 'Tidak ada step yang perlu di-reject untuk item ini.']);
            }

            // Check authorization
            if (!$currentStep->canApprove(auth()->id())) {
                return back()->withErrors(['error' => 'Anda tidak memiliki akses untuk reject item ini.']);
            }

            // Mark current step as rejected
            $currentStep->update([
                'status'      => 'rejected',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
                'comments'    => $request->comments,
            ]);

            // Auto-skip all remaining steps after the rejected one
            ApprovalItemStep::where('approval_request_id', $approvalRequest->id)
                ->where('approval_request_item_id', $item->id)
                ->where('step_number', '>', $currentStep->step_number)
                ->whereNotIn('status', ['approved', 'rejected', 'skipped'])
                ->update([
                    'status'      => 'skipped',
                    'approved_by' => auth()->id(),
                    'approved_at' => now(),
                    'comments'    => 'Otomatis dilewati karena step sebelumnya ditolak.',
                ]);

            // Mark item as rejected
            $item->update([
                'status'      => 'rejected',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
            ]);

            // Release CapEx reservation jika ada
            if ($item->capex_item_id) {
                app(CapexAllocationService::class)->releaseReservation(
                    $item,
                    'Item ditolak: ' . $request->rejected_reason
                );
                Log::info('🟩 CapEx reservation released (item rejected)', [
                    'capex_item_id' => $item->capex_item_id,
                    'item_id'       => $item->id,
                ]);
            }

            Log::info('Item rejected', [
                'item_id'     => $item->id,
                'step_number' => $currentStep->step_number,
                'approver_id' => auth()->id(),
                'reason'      => $request->comments,
            ]);

            // Aggregate request status (will mark request as rejected if any item rejected)
            $approvalRequest->refreshStatus();
            $approvalRequest->refresh();
            
            if ($approvalRequest->status === 'rejected') {
                app(\App\Services\NotificationService::class)->notifyRequesterRejected($approvalRequest, $request->comments);
            }

            DB::commit();

            // Redirect to same page with item_id to keep viewing single item
            return redirect()->route('approval-items.show', $item->id)
                ->with('success', 'Item berhasil di-reject.');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Item rejection failed', [
                'item_id' => $item->id,
                'error' => $e->getMessage(),
            ]);
            return back()->withErrors(['error' => 'Gagal reject item: ' . $e->getMessage()]);
        }
    }

    /**
     * Create purchasing item when item is approved
     */
    private function createPurchasingItem(ApprovalRequestItem $item): void
    {
        // Check if purchasing item already exists
        $exists = PurchasingItem::where('approval_request_id', $item->approval_request_id)
            ->where('master_item_id', $item->master_item_id)
            ->exists();

        if (!$exists) {
            PurchasingItem::create([
                'approval_request_id' => $item->approval_request_id,
                'master_item_id' => $item->master_item_id,
                'quantity' => $item->quantity,
                'status' => 'unprocessed',
            ]);

            Log::info('Purchasing item created', [
                'item_id' => $item->id,
                'master_item_id' => $item->master_item_id,
            ]);
        }
    }

    /**
     * Set item step back to pending (reset approval)
     */
    public function setPending(Request $request, ApprovalRequest $approvalRequest, ApprovalRequestItem $item)
    {
        $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        try {
            DB::beginTransaction();

            // Get current pending step
            $currentStep = $item->getCurrentPendingStep();

            if (!$currentStep) {
                return back()->withErrors(['error' => 'Tidak ada step yang dapat di-reset untuk item ini.']);
            }

            // Check authorization - only approver can reset
            if (!$currentStep->canApprove(auth()->id())) {
                return back()->withErrors(['error' => 'Anda tidak memiliki akses untuk reset item ini.']);
            }

            // Reset current step to pending
            $currentStep->update([
                'status' => 'pending',
                'approved_by' => null,
                'approved_at' => null,
                'comments' => 'Reset to pending: ' . $request->reason,
            ]);

            // Update item status to pending
            $item->update([
                'status'      => 'pending',
                'approved_by' => null,
                'approved_at' => null,
            ]);

            Log::info('Item reset to pending', [
                'item_id' => $item->id,
                'step_number' => $currentStep->step_number,
                'reset_by' => auth()->id(),
                'reason' => $request->reason,
            ]);

            // Aggregate request status
            $approvalRequest->refreshStatus();

            DB::commit();

            // Redirect to same page with item_id to keep viewing single item
            return redirect()->route('approval-items.show', $item->id)
                ->with('success', 'Item berhasil di-reset ke status pending.');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Item reset to pending failed', [
                'item_id' => $item->id,
                'error' => $e->getMessage(),
            ]);
            return back()->withErrors(['error' => 'Gagal reset item: ' . $e->getMessage()]);
        }
    }

}
