<?php
declare(strict_types=1);

namespace App\Services;

/**
 * 中国传统亲属称谓与世代层级推算服务（零外部依赖）。
 * 基于已确认的 person_relationships 构建有向邻接图，从指定焦点人物出发进行 BFS，
 * 同时输出每个人物的相对世代（generation，长辈为负、同辈为 0、晚辈为正）与中文称谓。
 */
final class KinshipService
{
    /**
     * @param list<array<string,mixed>> $persons
     * @param list<array<string,mixed>> $relations 仅传入已确认的关系或待过滤关系
     * @return array<int, array{term:string, generation:int, path:string}>
     */
    public static function computeFromFocus(int $focusPersonId, array $persons, array $relations): array
    {
        if ($persons === []) {
            return [];
        }

        $genderById = [];
        foreach ($persons as $p) {
            $pid = (int) ($p['id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $g = strtolower(trim((string) ($p['gender'] ?? 'unknown')));
            if (!in_array($g, ['male', 'female', 'unknown'], true)) {
                $g = 'unknown';
            }
            $genderById[$pid] = $g;
        }

        if ($focusPersonId <= 0 || !isset($genderById[$focusPersonId])) {
            $firstId = (int) array_key_first($genderById);
            $focusPersonId = $firstId;
        }

        /** @var array<int, list<array{to:int, step:string, delta:int}>> $adj */
        $adj = [];
        foreach ($relations as $rel) {
            if (isset($rel['status']) && (string) $rel['status'] !== 'confirmed') {
                continue;
            }
            $a = (int) ($rel['person_a_id'] ?? 0);
            $b = (int) ($rel['person_b_id'] ?? 0);
            $type = (string) ($rel['relationship_type'] ?? '');
            if ($a <= 0 || $b <= 0 || $a === $b || !isset($genderById[$a], $genderById[$b])) {
                continue;
            }

            // GenealogyService 约定：parent / adoptive_parent / step_parent 表示 A 是 B 的父母
            if (in_array($type, ['parent', 'adoptive_parent', 'step_parent'], true)) {
                $adj[$a][] = ['to' => $b, 'step' => 'child', 'delta' => 1];
                $adj[$b][] = ['to' => $a, 'step' => 'parent', 'delta' => -1];
            } elseif (in_array($type, ['child', 'adoptive_child', 'step_child'], true)) {
                $adj[$a][] = ['to' => $b, 'step' => 'parent', 'delta' => -1];
                $adj[$b][] = ['to' => $a, 'step' => 'child', 'delta' => 1];
            } elseif ($type === 'spouse') {
                $adj[$a][] = ['to' => $b, 'step' => 'spouse', 'delta' => 0];
                $adj[$b][] = ['to' => $a, 'step' => 'spouse', 'delta' => 0];
            } elseif ($type === 'sibling') {
                $adj[$a][] = ['to' => $b, 'step' => 'sibling', 'delta' => 0];
                $adj[$b][] = ['to' => $a, 'step' => 'sibling', 'delta' => 0];
            } else {
                $adj[$a][] = ['to' => $b, 'step' => 'other', 'delta' => 0];
                $adj[$b][] = ['to' => $a, 'step' => 'other', 'delta' => 0];
            }
        }

        /** @var array<int, array{steps:list<array{step:string, gender:string}>, generation:int}> $visited */
        $visited = [
            $focusPersonId => ['steps' => [], 'generation' => 0],
        ];
        $queue = [$focusPersonId];

        while ($queue !== []) {
            $curr = array_shift($queue);
            $state = $visited[$curr];
            if (count($state['steps']) >= 4) {
                continue;
            }
            foreach ($adj[$curr] ?? [] as $edge) {
                $next = $edge['to'];
                if (isset($visited[$next])) {
                    continue;
                }
                $nextSteps = $state['steps'];
                $nextSteps[] = ['step' => $edge['step'], 'gender' => $genderById[$next] ?? 'unknown'];
                $visited[$next] = [
                    'steps' => $nextSteps,
                    'generation' => $state['generation'] + $edge['delta'],
                ];
                $queue[] = $next;
            }
        }

        $result = [];
        foreach ($genderById as $pid => $_g) {
            if ($pid === $focusPersonId) {
                $result[$pid] = ['term' => '本人', 'generation' => 0, 'path' => 'self'];
                continue;
            }
            if (!isset($visited[$pid])) {
                $result[$pid] = ['term' => '族人', 'generation' => 0, 'path' => ''];
                continue;
            }
            $steps = $visited[$pid]['steps'];
            $result[$pid] = [
                'term' => self::resolveTerm($steps),
                'generation' => $visited[$pid]['generation'],
                'path' => implode('>', array_map(static fn (array $s): string => $s['step'], $steps)),
            ];
        }

        return $result;
    }

    /**
     * @param list<array{step:string, gender:string}> $steps
     */
    private static function resolveTerm(array $steps): string
    {
        $n = count($steps);
        if ($n === 0) {
            return '本人';
        }
        $lastGender = $steps[$n - 1]['gender'];

        if ($n === 1) {
            return self::singleStepLabel($steps[0]['step'], $lastGender);
        }

        if ($n === 2) {
            $s0 = $steps[0]['step'];
            $g0 = $steps[0]['gender'];
            $s1 = $steps[1]['step'];

            if ($s0 === 'parent' && $s1 === 'parent') {
                if ($g0 === 'male') {
                    return self::byGender($lastGender, '祖父', '祖母', '祖父母');
                }
                if ($g0 === 'female') {
                    return self::byGender($lastGender, '外祖父', '外祖母', '外祖父母');
                }
                return self::byGender($lastGender, '祖父/外祖父', '祖母/外祖母', '祖辈');
            }
            if ($s0 === 'parent' && $s1 === 'sibling') {
                if ($g0 === 'male') {
                    return self::byGender($lastGender, '伯父/叔父', '姑母', '伯叔姑');
                }
                if ($g0 === 'female') {
                    return self::byGender($lastGender, '舅父', '姨母', '舅姨');
                }
                return self::byGender($lastGender, '叔伯/舅父', '姑母/姨母', '长辈亲属');
            }
            if ($s0 === 'parent' && $s1 === 'spouse') {
                return self::byGender($lastGender, '父亲/继父', '母亲/继母', '父母配偶');
            }
            if ($s0 === 'child' && $s1 === 'child') {
                if ($g0 === 'male') {
                    return self::byGender($lastGender, '孙子', '孙女', '孙辈');
                }
                if ($g0 === 'female') {
                    return self::byGender($lastGender, '外孙', '外孙女', '外孙辈');
                }
                return self::byGender($lastGender, '孙/外孙', '孙女/外孙女', '孙辈');
            }
            if ($s0 === 'child' && $s1 === 'spouse') {
                return self::byGender($lastGender, '女婿', '儿媳', '子女配偶');
            }
            if ($s0 === 'spouse' && $s1 === 'parent') {
                if ($g0 === 'female') {
                    return self::byGender($lastGender, '岳父', '岳母', '岳父母');
                }
                if ($g0 === 'male') {
                    return self::byGender($lastGender, '公公', '婆婆', '公婆');
                }
                return self::byGender($lastGender, '岳父/公公', '岳母/婆婆', '配偶父母');
            }
            if ($s0 === 'spouse' && $s1 === 'sibling') {
                return self::byGender($lastGender, '内兄/小叔', '内姐/小姑', '配偶手足');
            }
            if ($s0 === 'sibling' && $s1 === 'child') {
                if ($g0 === 'male') {
                    return self::byGender($lastGender, '侄子', '侄女', '侄辈');
                }
                if ($g0 === 'female') {
                    return self::byGender($lastGender, '外甥', '外甥女', '甥辈');
                }
                return self::byGender($lastGender, '侄/外甥', '侄女/外甥女', '侄甥辈');
            }
            if ($s0 === 'sibling' && $s1 === 'spouse') {
                return self::byGender($lastGender, '姐夫/妹夫', '嫂子/弟媳', '手足配偶');
            }
        }

        if ($n === 3) {
            $s0 = $steps[0]['step'];
            $g0 = $steps[0]['gender'];
            $s1 = $steps[1]['step'];
            $g1 = $steps[1]['gender'];
            $s2 = $steps[2]['step'];

            if ($s0 === 'parent' && $s1 === 'parent' && $s2 === 'parent') {
                if ($g0 === 'male' && $g1 === 'male') {
                    return self::byGender($lastGender, '曾祖父', '曾祖母', '曾祖父母');
                }
                return self::byGender($lastGender, '外曾祖父', '外曾祖母', '曾祖辈');
            }
            if ($s0 === 'parent' && $s1 === 'sibling' && $s2 === 'child') {
                if ($g0 === 'male' && $g1 === 'male') {
                    return self::byGender($lastGender, '堂兄弟', '堂姐妹', '堂兄弟姐妹');
                }
                return self::byGender($lastGender, '表兄弟', '表姐妹', '表兄弟姐妹');
            }
            if ($s0 === 'parent' && $s1 === 'sibling' && $s2 === 'spouse') {
                if ($g0 === 'male') {
                    return self::byGender($lastGender, '姑父', '伯母/婶母', '伯婶姑父');
                }
                if ($g0 === 'female') {
                    return self::byGender($lastGender, '姨父', '舅母', '舅母姨父');
                }
            }
            if ($s0 === 'child' && $s1 === 'child' && $s2 === 'child') {
                return self::byGender($lastGender, '曾孙', '曾孙女', '曾孙辈');
            }
            if ($s0 === 'child' && $s1 === 'child' && $s2 === 'spouse') {
                return self::byGender($lastGender, '孙女婿', '孙媳妇', '孙辈配偶');
            }
        }

        $parts = [];
        foreach ($steps as $st) {
            $parts[] = self::singleStepLabel($st['step'], $st['gender']);
        }
        return implode('的', $parts);
    }

    private static function singleStepLabel(string $step, string $gender): string
    {
        return match ($step) {
            'parent' => self::byGender($gender, '父亲', '母亲', '父母'),
            'child' => self::byGender($gender, '儿子', '女儿', '子女'),
            'spouse' => self::byGender($gender, '丈夫', '妻子', '配偶'),
            'sibling' => self::byGender($gender, '兄弟', '姐妹', '兄弟姐妹'),
            default => '亲属',
        };
    }

    private static function byGender(string $gender, string $male, string $female, string $unknown): string
    {
        return match ($gender) {
            'male' => $male,
            'female' => $female,
            default => $unknown,
        };
    }
}
