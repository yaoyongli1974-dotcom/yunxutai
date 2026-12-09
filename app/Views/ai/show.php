<?php
use App\Core\Auth;
use App\Core\Policy;
use App\Services\AiWorkflowService;
/** @var array<string,mixed> $family */
/** @var array<string,mixed> $workflow */
/** @var list<array<string,mixed>> $steps */
$familyId = (int) $family['id'];
$output = json_decode((string) ($workflow['output_json'] ?? ''), true) ?: [];
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row">
        <div><p class="eyebrow">AI 任务详情</p><h1>#<?= (int) $workflow['id'] ?> · <?= e($workflow['workflow_type']) ?></h1></div>
        <a class="button button--ghost button--small" href="<?= e(url('/families/' . $familyId . '/ai')) ?>">返回工坊</a>
    </div>
    <div class="notice-card"><p>状态：<?= e($statusLabels[$workflow['status']] ?? $workflow['status']) ?> · 当前步骤：<?= e($workflow['current_step'] ?? '—') ?> · 重试：<?= (int) $workflow['retry_count'] ?> / <?= (int) $workflow['max_retries'] ?><?php if (!empty($workflow['error_message'])): ?> · 错误：<?= e($workflow['error_message']) ?><?php endif; ?></p></div>

    <?php
    $isRetryable = (string) $workflow['status'] === 'failed'
        && (int) $workflow['retry_count'] >= (int) $workflow['max_retries'];
    $canOperate = Policy::can('ai.workflow.create', ['family_id' => $familyId, 'family' => $family], Auth::user());
    ?>
    <?php if ($canOperate && $isRetryable): ?>
        <form method="post" action="<?= e(url('/families/' . $familyId . '/ai/workflows/' . (int) $workflow['id'] . '/retry')) ?>">
            <?= csrf_field() ?><button class="button button--small" type="submit">重新执行</button>
        </form>
    <?php elseif ($canOperate && in_array($workflow['status'], ['queued', 'failed'], true)): ?>
        <form method="post" action="<?= e(url('/families/' . $familyId . '/ai/workflows/' . (int) $workflow['id'] . '/run')) ?>">
            <?= csrf_field() ?><button class="button button--small" type="submit">执行任务</button>
        </form>
    <?php endif; ?>
    <?php if (in_array($workflow['status'], ['queued', 'failed', 'processing'], true) && Policy::can('ai.workflow.create', ['family_id' => $familyId, 'family' => $family], Auth::user())): ?>
        <form method="post" action="<?= e(url('/families/' . $familyId . '/ai/workflows/' . (int) $workflow['id'] . '/cancel')) ?>">
            <?= csrf_field() ?><button class="button button--ghost button--small" type="submit">取消任务</button>
        </form>
    <?php endif; ?>

    <section class="section section--tight">
        <h2>执行步骤</h2>
        <?php
        $stepLabels = [
            'queued' => '排队中', 'processing' => '执行中', 'completed' => '已完成',
            'failed' => '失败', 'skipped' => '已跳过', 'cancelled' => '已取消',
            'awaiting_review' => '待人工审核', 'approved' => '审核通过', 'rejected' => '审核驳回',
        ];
        ?>
        <table class="table">
            <?php foreach ($steps as $step): ?>
                <?php $state = (string) ($step['status'] ?? ''); ?>
                <tr>
                    <td><?= (int) $step['step_no'] ?></td>
                    <td><?= e($step['name']) ?></td>
                    <td><?= e($stepLabels[$state] ?? $state) ?></td>
                    <td><?= (int) ($step['step_attempt'] ?? 0) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </section>

    <?php if ($output !== []): ?>
    <section class="section section--tight">
        <h2>草稿输出（需人工审核）</h2>
        <div class="card"><p><?= nl2br(e((string) ($output['content'] ?? ''))) ?></p></div>
        <?php if (!empty($output['facts'])): ?>
            <h3>候选事实</h3>
            <?php foreach ($output['facts'] as $fact): ?>
                <div class="notice-card"><p class="small">AI 候选（非已核实事实） · <?= e($fact['fact_type'] ?? '') ?> · <?= e($fact['source_type'] ?? '') ?> · 待人工审核</p><p><?= e($fact['fact_content'] ?? '') ?></p></div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>
