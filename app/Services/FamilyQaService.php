<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;
use App\Services\Ai\AiClientFactory;

/**
 * 基于已审核家族档案的 AI 家族问答（严格溯源 RAG）。
 * 只检索当前访问者有权限查看且已审核通过/有效的事实、事件、档案、人物、口述片段与器物；
 * 无匹配证据时明确告知未找到，严禁脱离档案编造内容。
 */
final class FamilyQaService
{
    /**
     * @param array<string,mixed>|null $user
     * @return array{
     *   question:string,
     *   answer:string,
     *   citations:list<array{ref:int,source_type:string,source_label:string,title:string,date:string,excerpt:string,url:string}>,
     *   mode:string
     * }
     */
    public static function ask(?array $user, int $familyId, string $question): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw new HttpException(404, '家族不存在');
        }
        $question = trim($question);
        if ($question === '' || mb_strlen($question) > 500) {
            throw new HttpException(422, '请输入 500 字以内的家族史问题');
        }

        $role = Policy::familyRole($familyId, (int) ($user['id'] ?? 0));
        $isMember = $role !== null;
        $isEditor = in_array($role, ['owner', 'admin', 'genealogy_editor', 'archive_editor'], true);
        $userId = (int) ($user['id'] ?? 0);

        $corpus = self::collectApprovedCorpus($familyId, $isMember, $isEditor, $userId);
        $tokens = self::tokenize($question);
        $scored = [];

        foreach ($corpus as $item) {
            $haystack = mb_strtolower($item['title'] . ' ' . $item['text'] . ' ' . $item['date']);
            $score = 0;
            foreach ($tokens as $tk) {
                if (mb_strpos($haystack, $tk) !== false) {
                    $score += mb_strlen($tk) >= 2 ? 3 : 1;
                }
            }
            if ($score > 0) {
                $item['score'] = $score;
                $scored[] = $item;
            }
        }

        usort($scored, static fn (array $a, array $b): int => [$b['score'], $a['date']] <=> [$a['score'], $b['date']]);
        $top = array_slice($scored, 0, 8);

        if ($top === []) {
            Audit::log('family.qa_query', 'family', $familyId, ['hits' => 0], $userId ?: null);
            return [
                'question' => $question,
                'answer' => '在当前已审核并通过权限校验的家族档案中，暂未检索到与「' . $question . '」直接相关的记录。建议先在数字档案馆、时间轴或 AI 记忆工坊中补充并审核相关资料后再提问。',
                'citations' => [],
                'mode' => 'no_match',
            ];
        }

        $citations = [];
        $evidenceLines = [];
        foreach ($top as $idx => $item) {
            $ref = $idx + 1;
            $excerpt = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $item['text'])), 0, 180);
            $citations[] = [
                'ref' => $ref,
                'source_type' => $item['source_type'],
                'source_label' => $item['source_label'],
                'title' => $item['title'],
                'date' => $item['date'],
                'excerpt' => $excerpt,
                'url' => $item['url'],
            ];
            $evidenceLines[] = sprintf(
                '[来源%d]（%s · %s%s）：%s',
                $ref,
                $item['source_label'],
                $item['title'],
                $item['date'] !== '' ? ' · ' . $item['date'] : '',
                mb_substr($item['text'], 0, 320)
            );
        }

        $mode = 'local_rag';
        $answer = '';
        $aiEnabled = AiClientFactory::enabled();
        $client = null;
        if ($aiEnabled) {
            try {
                $client = AiClientFactory::makeFor('text');
            } catch (\Throwable) {
                $client = null;
            }
        }
        if ($client !== null) {
            try {
                $system = '你是严谨的家族史档案助理。你只能依据下方给出的已审核[来源N]资料回答问题，'
                    . '严禁补充或猜测资料之外的姓名、时间、地点、事件。每个关键结论后必须标注[来源N]引用编号；'
                    . '如果资料未提及某部分信息，请明确说明“已有已审核档案中未记载”。语气克制、平实。';
                $prompt = "问题：{$question}\n\n已审核家族档案证据：\n" . implode("\n", $evidenceLines);
                $answer = trim($client->generateText($system, $prompt));
                $mode = 'llm_rag';
            } catch (\Throwable) {
                $answer = '';
            }
        }

        if ($answer === '') {
            $mode = 'local_rag';
            $lines = ["根据家族中 {$family['name']} 已审核的 " . count($citations) . ' 条档案记录，为您整理如下溯源答复：', ''];
            foreach ($citations as $c) {
                $datePart = $c['date'] !== '' ? '（' . $c['date'] . '）' : '';
                $lines[] = sprintf('• %s%s：%s [来源%d]', $c['title'], $datePart, $c['excerpt'], $c['ref']);
            }
            $lines[] = '';
            $lines[] = '以上回答严格基于已审核档案原文摘录，未作任何未证实推断；如需查看原档请点击下方对应来源。';
            $answer = implode("\n", $lines);
        }

        Audit::log('family.qa_query', 'family', $familyId, [
            'hits' => count($citations),
            'mode' => $mode,
        ], $userId ?: null);

        return [
            'question' => $question,
            'answer' => $answer,
            'citations' => $citations,
            'mode' => $mode,
            'ai_enabled' => $aiEnabled,
        ];
    }

    /**
     * @return list<array{source_type:string,source_label:string,title:string,date:string,text:string,url:string}>
     */
    private static function collectApprovedCorpus(int $familyId, bool $isMember, bool $isEditor, int $userId): array
    {
        $items = [];

        // 1. 已审核人物档案
        $pSql = 'SELECT id, name, birth_date, death_date, birth_place, death_place, biography FROM family_persons WHERE family_id = ? AND deleted_at IS NULL';
        $pParams = [$familyId];
        if (!$isMember) {
            $pSql .= " AND privacy = 'public' AND verification_status = 'verified' AND death_date IS NOT NULL";
        } elseif (!$isEditor) {
            $pSql .= " AND (privacy IN ('public','family') OR created_by = ?)";
            $pParams[] = $userId;
        }
        foreach (Db::fetchAll($pSql . ' LIMIT 150', $pParams) as $p) {
            $bio = trim(implode(' ', array_filter([
                $p['birth_date'] ? '生于' . $p['birth_date'] : '',
                $p['birth_place'] ? '生于' . $p['birth_place'] : '',
                $p['death_date'] ? '卒于' . $p['death_date'] : '',
                $p['death_place'] ? '安葬/离世地' . $p['death_place'] : '',
                (string) ($p['biography'] ?? ''),
            ])));
            $items[] = [
                'source_type' => 'person',
                'source_label' => '人物档案',
                'title' => (string) $p['name'],
                'date' => (string) ($p['birth_date'] ?? ''),
                'text' => $bio !== '' ? $bio : (string) $p['name'],
                'url' => '/families/' . $familyId . '/persons/' . (int) $p['id'],
            ];
        }

        // 2. 家族时间轴大事记
        $eSql = "SELECT id, title, description, event_date, location FROM family_events WHERE family_id = ? AND status = 'active'";
        $eParams = [$familyId];
        if (!$isMember) {
            $eSql .= " AND privacy = 'public'";
        } elseif (!$isEditor) {
            $eSql .= " AND (privacy IN ('public','family') OR created_by = ?)";
            $eParams[] = $userId;
        }
        foreach (Db::fetchAll($eSql . ' LIMIT 200', $eParams) as $ev) {
            $items[] = [
                'source_type' => 'event',
                'source_label' => '家族大事记',
                'title' => (string) $ev['title'],
                'date' => (string) ($ev['event_date'] ?? ''),
                'text' => trim((string) ($ev['description'] ?? '') . ' ' . (string) ($ev['location'] ?? '')) ?: (string) $ev['title'],
                'url' => '/families/' . $familyId . '/timeline',
            ];
        }

        // 3. 数字档案馆
        $aSql = "SELECT id, title, description, archive_type, event_date, location FROM archives WHERE family_id = ? AND status = 'active' AND deleted_at IS NULL";
        $aParams = [$familyId];
        if (!$isMember) {
            $aSql .= " AND privacy = 'public'";
        } elseif (!$isEditor) {
            $aSql .= " AND (privacy IN ('public','family') OR created_by = ?)";
            $aParams[] = $userId;
        }
        foreach (Db::fetchAll($aSql . ' LIMIT 150', $aParams) as $ar) {
            $items[] = [
                'source_type' => 'archive',
                'source_label' => '数字档案',
                'title' => (string) $ar['title'],
                'date' => (string) ($ar['event_date'] ?? ''),
                'text' => trim((string) ($ar['description'] ?? '') . ' ' . (string) ($ar['location'] ?? '')) ?: (string) $ar['title'],
                'url' => '/archives/' . (int) $ar['id'],
            ];
        }

        // 4. 仅成员可见：已人工审核通过的记忆事实与口述史片段（未审核/待确认/已驳回绝不进入 RAG）
        if ($isMember) {
            $facts = Db::fetchAll(
                "SELECT id, fact_type, fact_content, source_location, person_id
                 FROM memory_facts
                 WHERE family_id = ? AND verification_status = 'confirmed'
                 ORDER BY id DESC LIMIT 150",
                [$familyId]
            );
            foreach ($facts as $f) {
                $url = !empty($f['person_id'])
                    ? '/families/' . $familyId . '/persons/' . (int) $f['person_id']
                    : '/families/' . $familyId . '/ai';
                $items[] = [
                    'source_type' => 'memory_fact',
                    'source_label' => '已确认事实',
                    'title' => (string) ($f['fact_type'] ?: '事实记录'),
                    'date' => '',
                    'text' => trim((string) $f['fact_content'] . ' ' . (string) ($f['source_location'] ?? '')),
                    'url' => $url,
                ];
            }

            $segments = Db::fetchAll(
                "SELECT s.id, s.speaker, s.corrected_transcript, s.transcript, os.title AS session_title
                 FROM oral_history_segments s
                 INNER JOIN oral_history_sessions os ON os.id = s.session_id
                 WHERE os.family_id = ? AND s.review_status = 'confirmed'
                 ORDER BY s.id DESC LIMIT 150",
                [$familyId]
            );
            foreach ($segments as $seg) {
                $txt = trim((string) ($seg['corrected_transcript'] ?: $seg['transcript']));
                if ($txt === '') {
                    continue;
                }
                $items[] = [
                    'source_type' => 'oral',
                    'source_label' => '已审口述史',
                    'title' => (string) $seg['session_title'] . ($seg['speaker'] ? ' · ' . (string) $seg['speaker'] : ''),
                    'date' => '',
                    'text' => $txt,
                    'url' => '/families/' . $familyId . '/ai',
                ];
            }
        }

        // 5. 传家宝器物
        $hSql = "SELECT id, name, era_label, current_custodian, provenance, story FROM family_heirlooms WHERE family_id = ? AND status = 'active'";
        $hParams = [$familyId];
        if (!$isMember) {
            $hSql .= " AND privacy = 'public'";
        } elseif (!$isEditor) {
            $hSql .= " AND (privacy IN ('public','family') OR created_by = ?)";
            $hParams[] = $userId;
        }
        foreach (Db::fetchAll($hSql . ' LIMIT 100', $hParams) as $hl) {
            $items[] = [
                'source_type' => 'heirloom',
                'source_label' => '传家宝',
                'title' => (string) $hl['name'],
                'date' => (string) ($hl['era_label'] ?? ''),
                'text' => trim((string) ($hl['provenance'] ?? '') . ' ' . (string) ($hl['story'] ?? '') . ' ' . (string) ($hl['current_custodian'] ?? '')),
                'url' => '/families/' . $familyId . '/heirlooms',
            ];
        }

        return $items;
    }

    /** @return list<string> */
    private static function tokenize(string $question): array
    {
        $clean = mb_strtolower(trim($question));
        $clean = (string) preg_replace('/[？?！!。，,、：:""“”‘’（）()\[\]\s]+/u', ' ', $clean);
        $stop = ['请问', '一下', '什么', '哪里', '哪年', '什么时候', '是谁', '有哪些', '怎么', '如何', '关于', '的', '了', '吗', '呢', '是'];
        $tokens = [];
        foreach (explode(' ', $clean) as $part) {
            $part = trim($part);
            if ($part === '' || in_array($part, $stop, true)) {
                continue;
            }
            $tokens[] = $part;
            $len = mb_strlen($part);
            if (preg_match('/[\x{4e00}-\x{9fff}]/u', $part) === 1 && $len >= 2) {
                for ($i = 0; $i <= $len - 2; $i++) {
                    $bi = mb_substr($part, $i, 2);
                    if (!in_array($bi, $stop, true)) {
                        $tokens[] = $bi;
                    }
                }
            }
        }
        return array_values(array_unique(array_filter($tokens, static fn (string $t): bool => mb_strlen($t) >= 2 || preg_match('/^[a-z0-9]+$/', $t) === 1)));
    }
}
