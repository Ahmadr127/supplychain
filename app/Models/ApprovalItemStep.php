<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Models\Department;
use App\Models\CapexItem;
use App\Models\ApprovalRequestItem;

class ApprovalItemStep extends Model
{
    use HasFactory;

    protected $fillable = [
        'approval_request_id',
        'approval_request_item_id',
        'master_item_id',
        'step_number',
        'step_name',
        'approver_type',
        'approver_id',
        'approver_role_id',
        'approver_department_id',
        'status',
        'approved_by',
        'approved_at',
        'comments',
        'required_action',
        'required_actions',  // JSON array — Option B (backward compatible with required_action string)
        'step_type',      // maker, approver, releaser
        'step_phase',     // approval, release
        'scope_process',  // Description of what this step does
        'selected_capex_id', // For Manager Unit to select CapEx ID
        // Conditional step fields removed
        // Skip tracking removed
    ];

    protected $casts = [
        'approved_at'      => 'datetime',
        'required_actions' => 'array',
    ];

    // ═══════════════════════════════════════════════════════════════════════════
    // RELATIONSHIPS
    // ═══════════════════════════════════════════════════════════════════════════

    public function approvalRequest()
    {
        return $this->belongsTo(ApprovalRequest::class, 'approval_request_id');
    }

    public function masterItem()
    {
        return $this->belongsTo(MasterItem::class, 'master_item_id');
    }

    public function requestItem()
    {
        return $this->belongsTo(ApprovalRequestItem::class, 'approval_request_item_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }


    public function selectedCapex()
    {
        return $this->belongsTo(CapexItem::class, 'selected_capex_id');
    }

    /**
     * Lampiran yang diunggah pada saat step ini di-approve.
     */
    public function attachments()
    {
        return $this->hasMany(ApprovalItemStepAttachment::class, 'approval_item_step_id');
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // REQUIRED ACTION HELPERS
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Check apakah step ini memiliki aksi tertentu.
     * Cek dari required_actions (JSON array) terlebih dahulu,
     * fallback ke required_action (string lama) untuk backward compatibility.
     */
    public function hasRequiredAction(string $action): bool
    {
        // Check JSON array first (Option B)
        if (!empty($this->required_actions) && is_array($this->required_actions)) {
            return in_array($action, $this->required_actions);
        }
        // Fallback to legacy string field
        return $this->required_action === $action;
    }

    /**
     * Check apakah step ini membutuhkan upload lampiran.
     * Upload lampiran bersifat nullable — tidak wajib jika tidak ada file.
     */
    public function needsAttachmentUpload(): bool
    {
        return $this->hasRequiredAction('upload_attachment');
    }

    /**
     * Dapatkan semua aksi yang dimiliki step ini sebagai array.
     * Berguna untuk tampilan UI dan response API.
     */
    public function getAllRequiredActions(): array
    {
        if (!empty($this->required_actions) && is_array($this->required_actions)) {
            return $this->required_actions;
        }
        if (!empty($this->required_action)) {
            return [$this->required_action];
        }
        return [];
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // STEP TYPE HELPERS
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Check if this is a Maker step
     */
    public function isMaker(): bool
    {
        return $this->step_type === 'maker';
    }

    /**
     * Check if this is an Approver step
     */
    public function isApprover(): bool
    {
        return $this->step_type === 'approver';
    }

    /**
     * Check if this is a Releaser step
     */
    public function isReleaser(): bool
    {
        return $this->step_type === 'releaser';
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // PHASE HELPERS
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Check if this step belongs to approval phase
     */
    public function isApprovalPhase(): bool
    {
        return ($this->step_phase ?? 'approval') === 'approval';
    }

    /**
     * Check if this step belongs to release phase
     */
    public function isReleasePhase(): bool
    {
        return ($this->step_phase ?? 'approval') === 'release';
    }

    /**
     * Check if this step belongs to purchasing phase
     */
    public function isPurchasingPhase(): bool
    {
        return ($this->step_phase ?? 'approval') === 'purchasing';
    }

    /**
     * Initial status when persisting workflow steps for an item.
     *
     * Approval and release steps use `pending`; visibility and order follow
     * `step_number` and prior-step completion (see getCurrentPendingStep()).
     * `pending_purchase` is reserved for purchasing-phase steps that must wait
     * until after release in the same template (sequencing after release).
     */
    public static function initialStatusForWorkflowStep(object $step, iterable $allWorkflowSteps): string
    {
        $stepPhase = $step->step_phase ?? 'approval';
        $stepNum   = (int) ($step->step_number ?? 0);

        if ($stepPhase === 'release') {
            return 'pending';
        }

        if ($stepPhase === 'purchasing') {
            $hasReleaseBefore = collect($allWorkflowSteps)->contains(
                fn($s) => (($s->step_phase ?? '') === 'release')
                    && ((int) ($s->step_number ?? 0) < $stepNum)
            );

            return $hasReleaseBefore ? 'pending_purchase' : 'pending';
        }

        return 'pending';
    }

    /**
     * Check if this step is waiting for purchasing to complete
     */
    public function isPendingPurchase(): bool
    {
        return $this->status === 'pending_purchase';
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // STATUS HELPERS
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Check if step is pending
     */
    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    /**
     * Check if step is approved
     */
    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    /**
     * Check if step is rejected
     */
    public function isRejected(): bool
    {
        return $this->status === 'rejected';
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // AUTHORIZATION
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Check if a user can approve this item step
     */
    public function canApprove(int $userId): bool
    {
        if ($this->status !== 'pending') {
            return false;
        }

        $user = User::find($userId);
        if (!$user)
            return false;

        // Item yang masih menunggu pengisian Technical Support (TS) belum boleh
        // diproses ke step berikutnya.
        if ($this->requestItem?->isWaitingForTs()) {
            return false;
        }

        if ($this->isPurchasingPhase() || $this->step_type === 'purchasing') {
            return false;
        }

        switch ($this->approver_type) {
            case 'user':
                return (int) $this->approver_id === (int) $userId;
            case 'role':
                return $user->role && (int) $user->role->id === (int) $this->approver_role_id;
            case 'department_manager':
                $dept = Department::find($this->approver_department_id);
                return $dept && (int) $dept->manager_id === (int) $userId;
            case 'requester_department_manager':
                if (!$this->approvalRequest || !$this->approvalRequest->requester)
                    return false;
                $primary = $this->approvalRequest->requester->departments()->wherePivot('is_primary', true)->first();
                return $primary && (int) $primary->manager_id === (int) $userId;
            case 'allocation_department_manager':
                // Find the item related to this step
                $requestItem = \App\Models\ApprovalRequestItem::where('approval_request_id', $this->approval_request_id)
                    ->where('master_item_id', $this->master_item_id)
                    ->first();

                if (!$requestItem || !$requestItem->allocationDepartment)
                    return false;

                return (int) $requestItem->allocationDepartment->manager_id === (int) $userId;
            case 'any_department_manager':
                return $user->departments()->wherePivot('is_manager', true)->exists();
            default:
                return false;
        }
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // CAPEX HELPERS
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Check if this step requires CapEx selection
     */
    public function requiresCapexSelection(): bool
    {
        return $this->required_action === 'select_capex';
    }

    /**
     * Check if this step requires FS creation
     */
    public function requiresFsCreation(): bool
    {
        return $this->required_action === 'create_fs';
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // SCOPES
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Scope: Approval phase steps only
     */
    public function scopeApprovalPhase($query)
    {
        return $query->where(function ($q) {
            $q->where('step_phase', 'approval')
                ->orWhereNull('step_phase');
        });
    }

    /**
     * Scope: Release phase steps only
     */
    public function scopeReleasePhase($query)
    {
        return $query->where('step_phase', 'release');
    }

    /**
     * Scope: Pending steps
     */
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    /**
     * Scope: Pending purchase steps (waiting for purchasing)
     */
    public function scopePendingPurchase($query)
    {
        return $query->where('status', 'pending_purchase');
    }

    /**
     * Scope: Steps that can be approved now
     */
    public function scopeActionable($query)
    {
        return $query->whereIn('status', ['pending']);
    }

    /**
     * Same approver-matching rules as ApprovalRequestController::pendingApprovals (main query).
     */
    public function scopeWhereUserMatchesStepApprover(Builder $query, User $user): Builder
    {
        $userRoles = $user->role ? [$user->role->id] : [];

        return $query->where(function ($q) use ($user, $userRoles) {
            $q->where('approver_id', $user->id)
                ->orWhereIn('approver_role_id', $userRoles)
                ->orWhere(function ($anyMgrQuery) use ($user) {
                    $anyMgrQuery->where('approver_type', 'any_department_manager')
                        ->whereExists(function ($exists) use ($user) {
                            $exists->select(DB::raw(1))
                                ->from('user_departments')
                                ->whereColumn('user_departments.user_id', DB::raw((string) (int) $user->id))
                                ->where('user_departments.is_manager', true);
                        });
                })
                ->orWhere(function ($reqMgrQuery) use ($user) {
                    $reqMgrQuery->where('approver_type', 'requester_department_manager')
                        ->whereExists(function ($exists) use ($user) {
                            $exists->select(DB::raw(1))
                                ->from('approval_requests')
                                ->join('user_departments', function ($join) {
                                    $join->on('user_departments.user_id', '=', 'approval_requests.requester_id')
                                        ->where('user_departments.is_primary', true);
                                })
                                ->join('departments', 'departments.id', '=', 'user_departments.department_id')
                                ->whereColumn('approval_requests.id', 'approval_item_steps.approval_request_id')
                                ->where('departments.manager_id', $user->id);
                        });
                })
                ->orWhere(function ($deptMgrQuery) use ($user) {
                    $deptMgrQuery->where('approver_type', 'department_manager')
                        ->whereExists(function ($exists) use ($user) {
                            $exists->select(DB::raw(1))
                                ->from('departments')
                                ->whereColumn('departments.id', 'approval_item_steps.approver_department_id')
                                ->where('departments.manager_id', $user->id);
                        });
                });
        });
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // PURCHASING SYNC HELPER
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Synchronize the workflow progress tracker with purchasing actions.
     * Marks the specific purchasing step as approved and activates the next step
     * strictly by step_number order (dynamic, not restricted by step_phase).
     */
    public static function syncPurchasingStep(int $approvalRequestId, int $masterItemId, string $actionType)
    {
        $step = static::where('approval_request_id', $approvalRequestId)
            ->where('master_item_id', $masterItemId)
            ->where('step_phase', 'purchasing')
            ->whereIn(
                'required_action',
                \App\Services\Purchasing\PurchasingTypeService::purchasingRequiredActionAliases($actionType)
            )
            ->whereIn('status', ['pending', 'pending_purchase'])
            ->first();

        if ($step) {
            $step->update([
                'status' => 'approved',
                'approved_by' => auth()->id() ?? 1, // fallback to System
                'approved_at' => now(),
            ]);

            // Find next step to activate
            $nextStep = static::where('approval_request_id', $approvalRequestId)
                ->where('master_item_id', $masterItemId)
                ->where('step_number', '>', $step->step_number)
                ->where('status', 'pending_purchase')
                ->orderBy('step_number')
                ->first();

            if ($nextStep) {
                $nextStep->update(['status' => 'pending']);

                // Generic notification for activated next step (workflow-driven).
                try {
                    app(\App\Services\NotificationService::class)->notifyStepApprover($nextStep);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Failed to notify activated step approver on dynamic step activation', [
                        'next_step_id' => $nextStep->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }
}

