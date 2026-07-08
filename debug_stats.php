<?php

// Bootstrap Laravel
require __DIR__ . '/vendor/autoload.php';
$app = require_once __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\User;
use App\Services\Dashboard\PendingApprovalsStatsService;

// Find the manager user from the screenshot
$name = 'GARCINIA SATIVA FIZRIA SETIADI';
$user = User::where('name', 'like', "%{$name}%")->first();

if (!$user) {
    echo "User containing name '$name' not found. Listing some users:\n";
    foreach (User::limit(10)->get() as $u) {
        echo "- ID: {$u->id}, Name: {$u->name}, Email: {$u->email}\n";
    }
    exit;
}

echo "Found user: ID={$user->id}, Name={$user->name}\n";

// Log in as this user so Auth::user() works in services
Auth::login($user);

$service = new PendingApprovalsStatsService();
$stats = $service->getStats();
$breakdown = $service->getBreakdown();

echo "\n--- PendingApprovalsStatsService ---\n";
echo "Stats:\n";
print_r($stats);
echo "\nBreakdown:\n";
print_r($breakdown);

// Let's also check the actual steps in DB that match the user
$userRoles = $user->role ? [$user->role->id] : [];
$query = \App\Models\ApprovalItemStep::where(function($q) use ($user, $userRoles) {
    $q->where('approver_id', $user->id)
      ->orWhereIn('approver_role_id', $userRoles)
      ->orWhere(function ($anyMgrQuery) use ($user) {
          $anyMgrQuery->where('approver_type', 'any_department_manager')
              ->whereExists(function ($exists) use ($user) {
                  $exists->select(DB::raw(1))
                      ->from('user_departments')
                      ->whereColumn('user_departments.user_id', DB::raw((int) $user->id))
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

$totalSteps = $query->count();
$pendingSteps = (clone $query)->where('status', 'pending')->count();

echo "\n--- DB Query Summary ---\n";
echo "Total steps for user: $totalSteps\n";
echo "Pending steps: $pendingSteps\n";

// Actionable steps count
$actionable = (clone $query)
    ->where('status', 'pending')
    ->whereNotExists(function ($sub) {
        $sub->select(DB::raw(1))
            ->from('approval_item_steps as prev')
            ->whereColumn('prev.approval_request_item_id', 'approval_item_steps.approval_request_item_id')
            ->whereColumn('prev.step_number', '<', 'approval_item_steps.step_number')
            ->whereNotIn('prev.status', ['approved', 'skipped']);
    })
    ->count();

// Blocked steps count
$blocked = (clone $query)
    ->where('status', 'pending')
    ->whereExists(function ($sub) {
        $sub->select(DB::raw(1))
            ->from('approval_item_steps as prev')
            ->whereColumn('prev.approval_request_item_id', 'approval_item_steps.approval_request_item_id')
            ->whereColumn('prev.step_number', '<', 'approval_item_steps.step_number')
            ->whereNotIn('prev.status', ['approved', 'skipped']);
    })
    ->count();

echo "Actionable pending steps: $actionable\n";
echo "Blocked pending steps: $blocked\n";
