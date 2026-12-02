<?php
require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$item = \App\Models\ApprovalRequestItem::find(5);
$step = $item->getCurrentPendingStep();

echo "item needs_ts     : ".var_export((bool) $item->needs_ts, true)."\n";
echo "current step no   : ".($step?->step_number)."\n";
echo "stepNeedsTs       : ".var_export($item->stepNeedsTs($step?->step_number), true)."\n";
echo "currentStepNeedsTs: ".var_export($item->currentStepNeedsTs(), true)."\n";

$controller = new \App\Http\Controllers\Api\ApprovalRequestApiController();
$m = new ReflectionMethod($controller, 'formatStep');
$m->setAccessible(true);
echo "formatStep        : ".json_encode($m->invoke($controller, $step))."\n";
