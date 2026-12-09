<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;

/**
 * 家谱标准格式 GEDCOM 5.5.1 双向导入/导出 + CSV 批量导入服务（零外部依赖）。
 * 严守隐私与关系治理原则：
 * - 在世人物一律默认 privacy = 'private'；
 * - 导入的亲属关系进入待审核候选队列（经 GenealogyService::submit 校验血缘循环），不绕过审核。
 */
final class GenealogyTransferService
{
    private const MAX_IMPORT_ROWS = 500;

    /**
     * 导出可见人物与已确认关系为标准 GEDCOM 5.5.1 (UTF-8) 文本。
     * @param array<string,mixed>|null $user
     */
    public static function exportGedcom(?array $user, int $familyId): string
    {
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw new HttpException(404, '家族不存在');
        }

        $persons = FamilyPersonService::listVisible($user, $familyId);
        $visibleIds = [];
        foreach ($persons as $p) {
            $visibleIds[(int) $p['id']] = $p;
        }

        $confirmed = Db::fetchAll(
            "SELECT person_a_id, person_b_id, relationship_type FROM person_relationships
             WHERE family_id = ? AND status = 'confirmed' ORDER BY id ASC",
            [$familyId]
        );

        $lines = [
            '0 HEAD',
            '1 SOUR YUNXUTAI',
            '2 NAME 云叙台 YunXuTai',
            '2 VERS ' . (defined('APP_VERSION') ? (string) APP_VERSION : 'v2.3.0'),
            '1 DATE ' . strtoupper(date('j M Y')),
            '1 GEDC',
            '2 VERS 5.5.1',
            '2 FORM LINEAGE-LINKED',
            '1 CHAR UTF-8',
            '1 NOTE ' . self::cleanGedcomText((string) $family['name']),
        ];

        foreach ($persons as $p) {
            $pid = (int) $p['id'];
            $sex = match ((string) ($p['gender'] ?? 'unknown')) {
                'male' => 'M',
                'female' => 'F',
                default => 'U',
            };
            $lines[] = '0 @I' . $pid . '@ INDI';
            $lines[] = '1 NAME ' . self::cleanGedcomText((string) $p['name']);
            $lines[] = '1 SEX ' . $sex;
            if (!empty($p['birth_date']) || !empty($p['birth_place'])) {
                $lines[] = '1 BIRT';
                if (!empty($p['birth_date'])) {
                    $lines[] = '2 DATE ' . self::toGedcomDate((string) $p['birth_date']);
                }
                if (!empty($p['birth_place'])) {
                    $lines[] = '2 PLAC ' . self::cleanGedcomText((string) $p['birth_place']);
                }
            }
            if (!empty($p['is_deceased']) || !empty($p['death_date']) || !empty($p['death_place'])) {
                $lines[] = '1 DEAT';
                if (!empty($p['death_date'])) {
                    $lines[] = '2 DATE ' . self::toGedcomDate((string) $p['death_date']);
                }
                if (!empty($p['death_place'])) {
                    $lines[] = '2 PLAC ' . self::cleanGedcomText((string) $p['death_place']);
                }
            }
            if (!empty($p['biography'])) {
                $lines[] = '1 NOTE ' . self::cleanGedcomText(mb_substr((string) $p['biography'], 0, 500));
            }
        }

        // 将已确认的配偶与亲子关系组装为 GEDCOM FAM 记录
        /** @var array<string, array{husb:?int, wife:?int, children:list<int>}> $famMap */
        $famMap = [];
        $spouseOf = [];
        foreach ($confirmed as $rel) {
            $a = (int) $rel['person_a_id'];
            $b = (int) $rel['person_b_id'];
            if (!isset($visibleIds[$a], $visibleIds[$b])) {
                continue;
            }
            if ((string) $rel['relationship_type'] === 'spouse') {
                $pair = $a < $b ? ($a . '-' . $b) : ($b . '-' . $a);
                $spouseOf[$a] = $b;
                $spouseOf[$b] = $a;
                if (!isset($famMap[$pair])) {
                    $gA = (string) ($visibleIds[$a]['gender'] ?? 'unknown');
                    $famMap[$pair] = $gA === 'female'
                        ? ['husb' => $b, 'wife' => $a, 'children' => []]
                        : ['husb' => $a, 'wife' => $b, 'children' => []];
                }
            }
        }

        foreach ($confirmed as $rel) {
            $a = (int) $rel['person_a_id'];
            $b = (int) $rel['person_b_id'];
            $type = (string) $rel['relationship_type'];
            if (!isset($visibleIds[$a], $visibleIds[$b])) {
                continue;
            }
            $parentId = 0;
            $childId = 0;
            if (in_array($type, ['parent', 'adoptive_parent', 'step_parent'], true)) {
                $parentId = $a;
                $childId = $b;
            } elseif (in_array($type, ['child', 'adoptive_child', 'step_child'], true)) {
                $parentId = $b;
                $childId = $a;
            }
            if ($parentId <= 0 || $childId <= 0) {
                continue;
            }
            $sp = $spouseOf[$parentId] ?? 0;
            $pair = $sp > 0
                ? ($parentId < $sp ? ($parentId . '-' . $sp) : ($sp . '-' . $parentId))
                : ('single-' . $parentId);
            if (!isset($famMap[$pair])) {
                $gP = (string) ($visibleIds[$parentId]['gender'] ?? 'unknown');
                $famMap[$pair] = $gP === 'female'
                    ? ['husb' => null, 'wife' => $parentId, 'children' => []]
                    : ['husb' => $parentId, 'wife' => null, 'children' => []];
            }
            if (!in_array($childId, $famMap[$pair]['children'], true)) {
                $famMap[$pair]['children'][] = $childId;
            }
        }

        $famSeq = 1;
        foreach ($famMap as $f) {
            $lines[] = '0 @F' . $famSeq . '@ FAM';
            if ($f['husb'] !== null) {
                $lines[] = '1 HUSB @I' . $f['husb'] . '@';
            }
            if ($f['wife'] !== null) {
                $lines[] = '1 WIFE @I' . $f['wife'] . '@';
            }
            foreach ($f['children'] as $cid) {
                $lines[] = '1 CHIL @I' . $cid . '@';
            }
            $famSeq++;
        }

        $lines[] = '0 TRLR';
        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * 解析并导入 GEDCOM 文件（支持 dryRun 预览）。
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function importGedcom(array $user, int $familyId, string $content, bool $dryRun = false): array
    {
        self::requireEdit($user, $familyId);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $rawLines = preg_split('/\r\n|\r|\n/', $content) ?: [];

        /** @var array<string, array<string,mixed>> $indis */
        $indis = [];
        /** @var list<array{husb:string, wife:string, children:list<string>}> $fams */
        $fams = [];

        $currType = '';
        $currId = '';
        $currSubTag = '';
        $currFamIdx = -1;

        foreach ($rawLines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^(\d+)\s+(?:(@[^@]+@)\s+)?([A-Z0-9_]+)(?:\s+(.*))?$/i', $line, $m) !== 1) {
                continue;
            }
            $level = (int) $m[1];
            $xref = $m[2];
            $tag = strtoupper($m[3]);
            $val = trim($m[4] ?? '');

            if ($level === 0) {
                $currSubTag = '';
                if ($tag === 'INDI' && $xref !== '') {
                    if (count($indis) >= self::MAX_IMPORT_ROWS) {
                        $currType = '';
                        continue;
                    }
                    $currType = 'INDI';
                    $currId = $xref;
                    $indis[$xref] = [
                        'xref' => $xref,
                        'name' => '',
                        'gender' => 'unknown',
                        'birth_date' => '',
                        'birth_place' => '',
                        'death_date' => '',
                        'death_place' => '',
                        'is_deceased' => 0,
                        'biography' => '',
                    ];
                } elseif ($tag === 'FAM') {
                    $currType = 'FAM';
                    $currFamIdx = count($fams);
                    $fams[] = ['husb' => '', 'wife' => '', 'children' => []];
                } else {
                    $currType = '';
                }
                continue;
            }

            if ($currType === 'INDI' && $currId !== '' && isset($indis[$currId])) {
                if ($level === 1) {
                    $currSubTag = $tag;
                    if ($tag === 'NAME') {
                        $indis[$currId]['name'] = trim(str_replace('/', '', $val));
                    } elseif ($tag === 'SEX') {
                        $indis[$currId]['gender'] = match (strtoupper($val)) {
                            'M' => 'male',
                            'F' => 'female',
                            default => 'unknown',
                        };
                    } elseif ($tag === 'DEAT') {
                        $indis[$currId]['is_deceased'] = 1;
                    } elseif ($tag === 'NOTE' && $val !== '') {
                        $indis[$currId]['biography'] = trim($indis[$currId]['biography'] . "\n" . $val);
                    }
                } elseif ($level === 2) {
                    if ($currSubTag === 'BIRT' && $tag === 'DATE') {
                        $indis[$currId]['birth_date'] = self::parseGedcomDate($val) ?? '';
                    } elseif ($currSubTag === 'BIRT' && $tag === 'PLAC') {
                        $indis[$currId]['birth_place'] = mb_substr($val, 0, 120);
                    } elseif ($currSubTag === 'DEAT' && $tag === 'DATE') {
                        $indis[$currId]['death_date'] = self::parseGedcomDate($val) ?? '';
                        $indis[$currId]['is_deceased'] = 1;
                    } elseif ($currSubTag === 'DEAT' && $tag === 'PLAC') {
                        $indis[$currId]['death_place'] = mb_substr($val, 0, 120);
                        $indis[$currId]['is_deceased'] = 1;
                    }
                }
            } elseif ($currType === 'FAM' && $currFamIdx >= 0 && $level === 1) {
                if ($tag === 'HUSB' && $val !== '') {
                    $fams[$currFamIdx]['husb'] = $val;
                } elseif ($tag === 'WIFE' && $val !== '') {
                    $fams[$currFamIdx]['wife'] = $val;
                } elseif ($tag === 'CHIL' && $val !== '') {
                    $fams[$currFamIdx]['children'][] = $val;
                }
            }
        }

        $parsedPersons = [];
        foreach ($indis as $xref => $p) {
            if ($p['name'] === '') {
                continue;
            }
            $parsedPersons[$xref] = $p;
        }
        if ($parsedPersons === []) {
            throw new HttpException(422, '未在 GEDCOM 文件中解析到有效人物记录');
        }

        $existingNames = self::existingPersonNameMap($familyId);
        $duplicates = [];
        foreach ($parsedPersons as $p) {
            if (isset($existingNames[$p['name']])) {
                $duplicates[] = $p['name'];
            }
        }

        $plannedRelations = [];
        foreach ($fams as $f) {
            if ($f['husb'] !== '' && $f['wife'] !== '' && isset($parsedPersons[$f['husb']], $parsedPersons[$f['wife']])) {
                $plannedRelations[] = ['a' => $f['husb'], 'b' => $f['wife'], 'type' => 'spouse'];
            }
            foreach ($f['children'] as $c) {
                if (!isset($parsedPersons[$c])) {
                    continue;
                }
                if ($f['husb'] !== '' && isset($parsedPersons[$f['husb']])) {
                    $plannedRelations[] = ['a' => $f['husb'], 'b' => $c, 'type' => 'parent'];
                }
                if ($f['wife'] !== '' && isset($parsedPersons[$f['wife']])) {
                    $plannedRelations[] = ['a' => $f['wife'], 'b' => $c, 'type' => 'parent'];
                }
            }
        }

        if ($dryRun) {
            return [
                'dry_run' => true,
                'person_count' => count($parsedPersons),
                'relation_count' => count($plannedRelations),
                'duplicates' => array_values(array_unique($duplicates)),
                'preview_persons' => array_slice(array_values($parsedPersons), 0, 20),
                'imported_persons' => 0,
                'imported_relations' => 0,
            ];
        }

        $xrefToPersonId = [];
        $importedPersons = 0;
        $importedRelations = 0;

        Db::transaction(static function () use (
            $user, $familyId, $parsedPersons, $plannedRelations, &$xrefToPersonId, &$importedPersons, &$importedRelations
        ): void {
            foreach ($parsedPersons as $xref => $p) {
                $isDeceased = (int) $p['is_deceased'] === 1 || $p['death_date'] !== '';
                $pid = FamilyPersonService::create($user, $familyId, [
                    'name' => $p['name'],
                    'gender' => $p['gender'],
                    'birth_date' => $p['birth_date'] !== '' ? $p['birth_date'] : null,
                    'death_date' => $p['death_date'] !== '' ? $p['death_date'] : null,
                    'birth_place' => $p['birth_place'],
                    'death_place' => $p['death_place'],
                    'biography' => $p['biography'],
                    'is_deceased' => $isDeceased ? 1 : 0,
                    'privacy' => $isDeceased ? 'family' : 'private',
                ]);
                $xrefToPersonId[$xref] = $pid;
                $importedPersons++;
            }

            foreach ($plannedRelations as $rel) {
                $aId = $xrefToPersonId[$rel['a']] ?? 0;
                $bId = $xrefToPersonId[$rel['b']] ?? 0;
                if ($aId <= 0 || $bId <= 0 || $aId === $bId) {
                    continue;
                }
                try {
                    GenealogyService::submit($user, $familyId, $aId, $bId, $rel['type'], 'GEDCOM 批量导入');
                    $importedRelations++;
                } catch (HttpException) {
                    // 跳过重复或冲突关系，不中断整批人物导入
                }
            }
        });

        Audit::log('genealogy.import_gedcom', 'family', $familyId, [
            'imported_persons' => $importedPersons,
            'imported_relations' => $importedRelations,
        ], (int) ($user['id'] ?? 0));

        return [
            'dry_run' => false,
            'person_count' => count($parsedPersons),
            'relation_count' => count($plannedRelations),
            'duplicates' => array_values(array_unique($duplicates)),
            'imported_persons' => $importedPersons,
            'imported_relations' => $importedRelations,
        ];
    }

    /**
     * CSV 批量导入人物与基础亲属关系（支持预览与回滚）。
     * 列顺序：姓名,性别,出生日期,逝世日期,出生地,是否在世,父亲姓名,母亲姓名,配偶姓名,简介
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function importCsv(array $user, int $familyId, string $csvContent, bool $dryRun = false): array
    {
        self::requireEdit($user, $familyId);
        $csvContent = preg_replace('/^\xEF\xBB\xBF/', '', $csvContent) ?? $csvContent;
        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            throw new HttpException(500, '无法初始化 CSV 解析缓冲区');
        }
        fwrite($fh, $csvContent);
        rewind($fh);

        $rows = [];
        $lineNo = 0;
        while (($cols = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            $lineNo++;
            if ($cols === [null]) {
                continue;
            }
            $first = trim((string) ($cols[0] ?? ''));
            if ($lineNo === 1 && in_array($first, ['姓名', 'name', 'Name', '人物姓名'], true)) {
                continue;
            }
            if ($first === '') {
                continue;
            }
            if (count($rows) >= self::MAX_IMPORT_ROWS) {
                break;
            }
            $genderRaw = strtolower(trim((string) ($cols[1] ?? '')));
            $gender = match ($genderRaw) {
                '男', 'm', 'male' => 'male',
                '女', 'f', 'female' => 'female',
                default => 'unknown',
            };
            $birthDate = self::normalizeDate(trim((string) ($cols[2] ?? '')));
            $deathDate = self::normalizeDate(trim((string) ($cols[3] ?? '')));
            $birthPlace = mb_substr(trim((string) ($cols[4] ?? '')), 0, 120);
            $livingRaw = trim((string) ($cols[5] ?? ''));
            $isDeceased = $deathDate !== '' || in_array($livingRaw, ['否', '已故', '逝世', '0', 'false', 'no'], true);

            $rows[] = [
                'name' => mb_substr($first, 0, 80),
                'gender' => $gender,
                'birth_date' => $birthDate,
                'death_date' => $deathDate,
                'birth_place' => $birthPlace,
                'is_deceased' => $isDeceased ? 1 : 0,
                'father_name' => trim((string) ($cols[6] ?? '')),
                'mother_name' => trim((string) ($cols[7] ?? '')),
                'spouse_name' => trim((string) ($cols[8] ?? '')),
                'biography' => mb_substr(trim((string) ($cols[9] ?? '')), 0, 2000),
            ];
        }
        fclose($fh);

        if ($rows === []) {
            throw new HttpException(422, 'CSV 文件中没有解析到有效的人物数据行');
        }

        $existingNames = self::existingPersonNameMap($familyId);
        $duplicates = [];
        foreach ($rows as $r) {
            if (isset($existingNames[$r['name']])) {
                $duplicates[] = $r['name'];
            }
        }

        if ($dryRun) {
            return [
                'dry_run' => true,
                'person_count' => count($rows),
                'duplicates' => array_values(array_unique($duplicates)),
                'preview_persons' => array_slice($rows, 0, 20),
                'imported_persons' => 0,
                'imported_relations' => 0,
            ];
        }

        $nameToId = $existingNames;
        $importedPersons = 0;
        $importedRelations = 0;

        Db::transaction(static function () use (
            $user, $familyId, $rows, &$nameToId, &$importedPersons, &$importedRelations
        ): void {
            $createdList = [];
            foreach ($rows as $r) {
                $pid = FamilyPersonService::create($user, $familyId, [
                    'name' => $r['name'],
                    'gender' => $r['gender'],
                    'birth_date' => $r['birth_date'] !== '' ? $r['birth_date'] : null,
                    'death_date' => $r['death_date'] !== '' ? $r['death_date'] : null,
                    'birth_place' => $r['birth_place'],
                    'biography' => $r['biography'],
                    'is_deceased' => (int) $r['is_deceased'],
                    'privacy' => (int) $r['is_deceased'] === 1 ? 'family' : 'private',
                ]);
                $nameToId[$r['name']] = $pid;
                $createdList[] = [$pid, $r];
                $importedPersons++;
            }

            foreach ($createdList as [$pid, $r]) {
                foreach (['father_name', 'mother_name'] as $pField) {
                    $pName = $r[$pField];
                    if ($pName !== '' && isset($nameToId[$pName]) && $nameToId[$pName] !== $pid) {
                        try {
                            GenealogyService::submit($user, $familyId, $nameToId[$pName], $pid, 'parent', 'CSV 批量导入');
                            $importedRelations++;
                        } catch (HttpException) {
                            // 忽略重复或冲突关系
                        }
                    }
                }
                if ($r['spouse_name'] !== '' && isset($nameToId[$r['spouse_name']]) && $nameToId[$r['spouse_name']] !== $pid) {
                    try {
                        GenealogyService::submit($user, $familyId, $pid, $nameToId[$r['spouse_name']], 'spouse', 'CSV 批量导入');
                        $importedRelations++;
                    } catch (HttpException) {
                        // 忽略
                    }
                }
            }
        });

        Audit::log('genealogy.import_csv', 'family', $familyId, [
            'imported_persons' => $importedPersons,
            'imported_relations' => $importedRelations,
        ], (int) ($user['id'] ?? 0));

        return [
            'dry_run' => false,
            'person_count' => count($rows),
            'duplicates' => array_values(array_unique($duplicates)),
            'imported_persons' => $importedPersons,
            'imported_relations' => $importedRelations,
        ];
    }

    /** @param array<string,mixed> $user */
    private static function requireEdit(array $user, int $familyId): void
    {
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        Policy::require('person.edit', ['family_id' => $familyId, 'family' => $family], $user);
    }

    /** @return array<string, int> */
    private static function existingPersonNameMap(int $familyId): array
    {
        $rows = Db::fetchAll('SELECT id, name FROM family_persons WHERE family_id = ? AND deleted_at IS NULL', [$familyId]);
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['name']] = (int) $row['id'];
        }
        return $map;
    }

    private static function cleanGedcomText(string $text): string
    {
        return trim((string) preg_replace('/[\r\n]+/', ' ', $text));
    }

    private static function toGedcomDate(string $iso): string
    {
        $months = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m) === 1) {
            $mo = max(1, min(12, (int) $m[2]));
            return (int) $m[3] . ' ' . $months[$mo - 1] . ' ' . $m[1];
        }
        return $iso;
    }

    private static function parseGedcomDate(string $val): ?string
    {
        $val = strtoupper(trim($val));
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $val, $m) === 1) {
            return sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3]);
        }
        $months = ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12];
        if (preg_match('/(\d{1,2})\s+(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)\s+(\d{4})/', $val, $m) === 1) {
            return sprintf('%04d-%02d-%02d', (int) $m[3], $months[$m[2]], (int) $m[1]);
        }
        if (preg_match('/(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)\s+(\d{4})/', $val, $m) === 1) {
            return sprintf('%04d-%02d-01', (int) $m[2], $months[$m[1]]);
        }
        if (preg_match('/\b(\d{4})\b/', $val, $m) === 1) {
            return sprintf('%04d-01-01', (int) $m[1]);
        }
        return null;
    }

    private static function normalizeDate(string $raw): string
    {
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $raw, $m) === 1) {
            return sprintf('%04d-%02d-%02d', (int) $m[1], max(1, min(12, (int) $m[2])), max(1, min(31, (int) $m[3])));
        }
        return '';
    }
}
