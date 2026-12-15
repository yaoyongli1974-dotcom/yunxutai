<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\Policy;
use App\Core\Storage;
use App\Core\Str;
use App\Models\Article;
use App\Models\Claim;
use App\Models\DataRequest;
use App\Models\LifeEvent;
use App\Models\Media;
use App\Models\Member;
use App\Models\Memorial;
use App\Models\Message;
use App\Models\Report;
use App\Models\ServiceRequest;
use App\Models\Tribute;
use App\Models\User;
use App\Services\ArchiveService;
use App\Services\ArchiveStorageService;
use App\Services\ExhibitionService;
use App\Services\FamilyPersonService;
use App\Services\FamilyService;
use App\Services\FamilyTimelineService;
use App\Services\GenealogyService;
use App\Services\HeirloomService;
use App\Services\StorageQuotaService;

final class DemoSeeder
{
    private const DEMO_PASSWORD = 'Demo@123456';

    public static function run(): array
    {
        if (Memorial::findBySlug('zhang-mingyuan') !== null) {
            return ['skipped' => true, 'message' => '演示数据已存在'];
        }

        $demoId = self::user('demo@example.com', self::DEMO_PASSWORD, '林晚');
        $familyId = self::user('family@example.com', self::DEMO_PASSWORD, '张宁');
        $claimantId = self::user('claimant@example.com', self::DEMO_PASSWORD, '王远');

        $memorialId = Memorial::create(
            [
                'slug' => 'zhang-mingyuan',
                'title' => '纪念张明远',
                'summary' => '他把一生留在讲台与书桌之间，也把温和与好奇留给了我们。',
                'visibility' => 'public',
            ],
            [
                'full_name' => '张明远',
                'gender' => 'male',
                'birth_date' => '1942-03-12',
                'death_date' => '2023-11-08',
                'birth_place' => '江苏苏州',
                'death_place' => '江苏苏州',
                'bio' => "张明远，1942 年生于苏州平江路。青年时代求学于南京，毕业后赴西北工作十余年，1978 年回到苏州，在中学教授物理直至退休。\n\n他喜欢修旧收音机，喜欢在夏夜辨认星座，也喜欢把家里每一件旧物背后的来历讲给孩子们听。晚年他整理家谱，留下了大量手写笔记。\n\n2023 年 11 月，他在家中安详离世。",
            ],
            $demoId
        );

        $admin = User::findByEmail((string) config('app.admin_email'));

        Memorial::update($memorialId, [
            'status' => 'active',
            'allow_search_index' => 1,
            'allow_guestbook' => 1,
            'moderate_messages' => 1,
            'published_at' => date('Y-m-d H:i:s', strtotime('-40 days')),
            'verification_status' => 'verified',
            'verification_method' => 'death_certificate',
            'verified_at' => date('Y-m-d H:i:s', strtotime('-39 days')),
            'verified_by' => $admin !== null ? (int) $admin['id'] : null,
        ]);

        Member::upsert($memorialId, $familyId, 'editor', $demoId);

        $events = [
            ['1942-03-12', '出生于苏州', '在平江路附近的老宅出生，家中排行第三。', '江苏苏州'],
            ['1965-08-01', '赴西北工作', '大学毕业后响应号召，赴西北从事技术工作。', '甘肃兰州'],
            ['1978-09-01', '回到苏州任教', '回到家乡，在中学教授物理，直到退休。', '江苏苏州'],
            ['2003-06-30', '退休', '离开讲台，开始整理家谱与旧照片。', '江苏苏州'],
            ['2023-11-08', '安详离世', '在家中离世，家人陪伴在侧。', '江苏苏州'],
        ];
        foreach ($events as $index => $event) {
            LifeEvent::create($memorialId, [
                'event_date' => $event[0],
                'year_label' => '',
                'title' => $event[1],
                'description' => $event[2],
                'location' => $event[3],
                'sort_order' => $index,
            ], $demoId);
        }

        Article::create($memorialId, [
            'title' => '父亲的书桌',
            'content' => "父亲的书桌靠窗，桌面右角有一道很深的划痕，是年轻时搬家具留下的。\n\n他总把正在读的书摊开扣在桌上，像随时会回来继续读。抽屉里有几只旧钢笔、一叠写满公式的纸，还有我们小时候的成绩单——他一直留着。\n\n整理遗物时，我在最底层找到一本笔记本，扉页上写着：“把知道的事记下来，是为了以后有人问起。”\n\n这句话，大概也是这个纪念馆的由来。",
            'author_name' => '张宁',
            'status' => 'published',
        ], $familyId);

        Article::create($memorialId, [
            'title' => '他教我们认星星',
            'content' => "夏天的晚上，父亲会搬两把竹椅到院子里，指着天空教我们认北斗七星。\n\n他说，星星的光要走很多年才到我们眼睛里，所以我们现在看到的，其实是很久以前的它们。\n\n那时不懂这句话。现在再抬头，才明白记忆也是这样——它从很远的地方赶来，落在我们身上。",
            'author_name' => '林晚',
            'status' => 'published',
        ], $demoId);

        Article::create($memorialId, [
            'title' => '旧信札记（待整理）',
            'content' => '整理父亲留下的信件时，发现他与旧友往来近四十年。部分信件涉及他人隐私，需要逐封核对后再决定是否公开。',
            'author_name' => '张宁',
            'status' => 'pending',
        ], $familyId);

        $photoIds = [];
        $photos = [
            ['study.jpg', '书房的一角', [214, 199, 176], [116, 101, 84]],
            ['garden.jpg', '院子里的夏天', [204, 210, 193], [92, 104, 88]],
            ['dusk.jpg', '傍晚的窗', [213, 193, 182], [104, 94, 97]],
        ];
        foreach ($photos as $index => $photo) {
            $file = self::makeImage($photo[0], $photo[2], $photo[3]);
            $photoIds[] = Media::create($memorialId, $demoId, $file, 'photo', 'visitors', $photo[1]);
        }
        Media::setCover($memorialId, $photoIds[0]);

        Message::create($memorialId, $demoId, '林晚', '爸，家里一切都好。院子里的桂花又开了，香味和你在的时候一样。', Str::ipHash('127.0.0.1'), 'visible');
        Message::create($memorialId, $familyId, '张宁', '整理书房时找到你的备课本，字还是那么工整。等有空，我会把里面的批注慢慢录入。', Str::ipHash('127.0.0.1'), 'visible');
        Message::create($memorialId, $familyId, '张宁', '今年清明我们去看你，带了你喜欢的青团。', Str::ipHash('127.0.0.1'), 'visible');
        Message::create($memorialId, $demoId, '林晚', '想你了。', Str::ipHash('127.0.0.1'), 'visible');
        Message::create($memorialId, null, '一位老同事', '张老师，谢谢您当年在课堂上对我的鼓励。', Str::ipHash('127.0.0.1'), 'pending');

        foreach (['flower' => 3, 'candle' => 2, 'incense' => 2, 'bow' => 1] as $type => $count) {
            for ($i = 0; $i < $count; $i++) {
                Tribute::create(
                    $memorialId,
                    $i % 2 === 0 ? $demoId : $familyId,
                    $type,
                    $type === 'flower' ? '愿花香常在。' : null,
                    false,
                    Str::ipHash('127.0.0.1'),
                    'visible'
                );
            }
        }

        Claim::create($memorialId, $claimantId, '远房侄子', '看到纪念馆由表姐维护，希望能补充一些祖父留下的家族资料，并协助校对早年经历。', '可提供家族合影与通信记录。');

        $reportMessageId = Message::create($memorialId, null, '访客', '这条留言用于演示举报处理流程。', Str::ipHash('127.0.0.1'), 'visible');
        Report::create([
            'target_type' => 'message',
            'target_id' => $reportMessageId,
            'memorial_id' => $memorialId,
            'reporter_user_id' => $claimantId,
            'reporter_name' => '王远',
            'contact' => 'claimant@example.com',
            'reason' => 'privacy',
            'detail' => '这条留言涉及在世亲属的姓名与住址，希望平台核实并处理。',
        ]);

        ServiceRequest::create($claimantId, $memorialId, '王远', 'claimant@example.com', 'photo_restore', '家中有几张 1970 年代的老照片，希望修复后用于家族档案整理。');
        DataRequest::create($demoId, $memorialId, 'export', '希望导出纪念馆当前的文字与照片清单，用于家庭备份。');

        $familyWorkspaceId = self::seedFamilyWorkspace($demoId, $familyId, $claimantId, $memorialId);

        Audit::log('seed.demo', 'memorial', $memorialId);

        return [
            'skipped' => false,
            'message' => '演示数据已创建',
            'memorial_id' => $memorialId,
            'family_id' => $familyWorkspaceId > 0 ? $familyWorkspaceId : null,
            'family_url' => $familyWorkspaceId > 0 ? '/families/' . $familyWorkspaceId : null,
            'users' => [
                'demo@example.com' => self::DEMO_PASSWORD,
                'family@example.com' => self::DEMO_PASSWORD,
                'claimant@example.com' => self::DEMO_PASSWORD,
            ],
        ];
    }

    /**
     * 演示家族空间：张氏家族（人物谱系、关系、支系、大事记、档案、传家宝、数字展馆）。
     * 林晚（demo@example.com）为负责人，张宁为管理员，王远为普通成员。
     * 返回新建家族 ID；家族已存在时跳过并返回 0。
     */
    private static function seedFamilyWorkspace(int $ownerUserId, int $familyUserId, int $claimantUserId, int $memorialId): int
    {
        if ((int) Db::value('SELECT COUNT(*) FROM families WHERE slug = ?', ['zhang-family']) > 0) {
            return 0;
        }
        $owner = User::find($ownerUserId);
        if ($owner === null) {
            throw new \RuntimeException('演示家族负责人不存在');
        }

        // 说明：Db::transaction 不支持嵌套，而 FamilyService/GenealogyService 等内部已各自开事务，
        // 因此这里不额外套外层事务；失败时统一补偿（删除该家族，级联清理成员/人物/档案等从属数据），
        // 避免留下半截演示数据。档案文件本身不进入本清理范围（与档案删除的保留策略一致）。
        try {
            $familyId = self::buildFamilyWorkspace($owner, $ownerUserId, $familyUserId, $claimantUserId, $memorialId);
        } catch (\Throwable $e) {
            $stale = (int) Db::value('SELECT id FROM families WHERE slug = ? LIMIT 1', ['zhang-family']);
            if ($stale > 0) {
                self::removeWorkspace($stale);
            }
            Policy::clearCache();
            throw $e;
        }

        Audit::log('seed.demo.family', 'family', $familyId, ['slug' => 'zhang-family'], $ownerUserId);
        return $familyId;
    }

    /**
     * 补偿清理演示家族：family_branches 的自引用外键在级联删除时会触发约束错误，
     * 且 archives 外键为 RESTRICT，因此先按依赖顺序显式清理，再删除家族本身。
     */
    private static function removeWorkspace(int $familyId): void
    {
        Db::query(
            'DELETE apl FROM archive_person_links apl INNER JOIN archives a ON a.id = apl.archive_id WHERE a.family_id = ?',
            [$familyId]
        );
        Db::query(
            'DELETE l FROM archive_tag_links l INNER JOIN archives a ON a.id = l.archive_id WHERE a.family_id = ?',
            [$familyId]
        );
        Db::query('DELETE FROM archive_files WHERE archive_id IN (SELECT id FROM archives WHERE family_id = ?)', [$familyId]);
        Db::query('DELETE FROM archives WHERE family_id = ?', [$familyId]);
        Db::query('DELETE FROM family_branches WHERE family_id = ?', [$familyId]);
        Db::query('DELETE FROM families WHERE id = ?', [$familyId]);
    }

    /** 演示家族空间的构建步骤（被 seedFamilyWorkspace 调用，失败时由调用方补偿清理）。 */
    private static function buildFamilyWorkspace(array $owner, int $ownerUserId, int $familyUserId, int $claimantUserId, int $memorialId): int
    {
        $familyId = FamilyService::create($owner, '张氏家族', 'zhang-family', [
            'surname' => '张',
            'description' => '苏州平江路一支。三代人往来于苏州与西北之间，家中留有大量手写家谱、信札与旧物。',
            'origin_place' => '江苏苏州',
            'privacy' => 'private',
        ]);

        // 负责人由 FamilyService::create 写入；协作者直写 family_members（角色只能由服务流程写入）。
        Db::insert('family_members', [
            'family_id' => $familyId,
            'user_id' => $familyUserId,
            'role' => 'admin',
            'status' => 'active',
            'joined_at' => date('Y-m-d H:i:s', strtotime('-30 days')),
            'invited_by' => $ownerUserId,
        ]);
        Db::insert('family_members', [
            'family_id' => $familyId,
            'user_id' => $claimantUserId,
            'role' => 'member',
            'status' => 'active',
            'joined_at' => date('Y-m-d H:i:s', strtotime('-20 days')),
            'invited_by' => $ownerUserId,
        ]);

        // 人物谱系：祖孙三代。活人资料必须保持私密；逝者可设为家族内可见。
        $persons = [
            'dechang' => ['name' => '张德昌', 'gender' => 'male', 'birth_date' => '1910-05-02', 'death_date' => '1980-12-19', 'birth_place' => '江苏苏州', 'death_place' => '江苏苏州', 'is_deceased' => 1, 'privacy' => 'family', 'biography' => '张明远之父，早年在苏州做木器手艺，晚年迁居城郊。'],
            'mingyuan' => ['name' => '张明远', 'gender' => 'male', 'birth_date' => '1942-03-12', 'death_date' => '2023-11-08', 'birth_place' => '江苏苏州', 'death_place' => '江苏苏州', 'is_deceased' => 1, 'privacy' => 'family', 'biography' => '中学物理教师，晚年整理家谱，留下大量手写笔记。'],
            'xiulan' => ['name' => '王秀兰', 'gender' => 'female', 'birth_date' => '1945-08-21', 'death_date' => null, 'birth_place' => '江苏无锡', 'death_place' => null, 'is_deceased' => 0, 'privacy' => 'private', 'biography' => '张明远之妻，退休前在苏州一所小学任教。'],
            'ning' => ['name' => '张宁', 'gender' => 'male', 'birth_date' => '1972-04-16', 'death_date' => null, 'birth_place' => '甘肃兰州', 'death_place' => null, 'is_deceased' => 0, 'privacy' => 'private', 'biography' => '张明远之子，现居苏州，负责整理父亲的备课本与旧信。'],
            'wan' => ['name' => '林晚', 'gender' => 'female', 'birth_date' => '1978-09-03', 'death_date' => null, 'birth_place' => '江苏苏州', 'death_place' => null, 'is_deceased' => 0, 'privacy' => 'private', 'biography' => '张明远之女，纪念馆的维护者，长期整理家族数字档案。'],
        ];
        $personIds = [];
        foreach ($persons as $key => $data) {
            $personIds[$key] = FamilyPersonService::create($owner, $familyId, $data);
        }

        // 张明远人物档案关联已有纪念馆。
        FamilyPersonService::linkMemorial($owner, $familyId, $personIds['mingyuan'], $memorialId, '之子张宁、之女林晚共同维护的纪念馆');

        // 关系候选提交后走审核确认，避免绕过人工复核流程。
        $relations = [
            ['mingyuan', 'dechang', 'child', '张德昌之子'],
            ['mingyuan', 'xiulan', 'spouse', '夫妻'],
            ['mingyuan', 'ning', 'parent', '父子'],
            ['mingyuan', 'wan', 'parent', '父女'],
            ['xiulan', 'ning', 'parent', '母子'],
        ];
        foreach ($relations as $relation) {
            $relationId = GenealogyService::submit(
                $owner,
                $familyId,
                $personIds[$relation[0]],
                $personIds[$relation[1]],
                $relation[2],
                $relation[3]
            );
            GenealogyService::review($owner, $familyId, $relationId, 'confirmed');
        }

        // 支系：平江路本支下分长房、次房。
        $mainBranch = GenealogyService::createBranch($owner, $familyId, '平江路本支', null);
        $elderBranch = GenealogyService::createBranch($owner, $familyId, '长房（张宁一支）', $mainBranch);
        GenealogyService::createBranch($owner, $familyId, '次房（林晚一支）', $mainBranch);
        GenealogyService::assignBranch($owner, $familyId, $personIds['ning'], $elderBranch);

        // 家族大事记：迁居、修谱、诞辰。私密家族只有成员能读到 public 事件，故可安全用于展馆。
        $migrationEvent = FamilyTimelineService::create($owner, $familyId, [
            'title' => '迁居苏州平江路',
            'event_date' => '1951-10-02',
            'event_type' => 'migration',
            'location' => '江苏苏州',
            'description' => '张德昌带着全家搬到平江路老宅，此后三代人在此居住。',
            'privacy' => 'public',
            'person_ids' => [$personIds['dechang'], $personIds['mingyuan']],
        ]);
        FamilyTimelineService::create($owner, $familyId, [
            'title' => '张明远赴西北工作',
            'event_date' => '1965-08-01',
            'event_type' => 'migration',
            'location' => '甘肃兰州',
            'description' => '大学毕业后响应号召赴西北从事技术工作，张宁在此期间出生。',
            'privacy' => 'family',
            'person_ids' => [$personIds['mingyuan'], $personIds['ning']],
        ]);
        $birthdayEvent = FamilyTimelineService::create($owner, $familyId, [
            'title' => '张明远八十诞辰纪念',
            'event_date' => '2022-03-12',
            'event_type' => 'birthday',
            'location' => '江苏苏州',
            'description' => '家人围坐一起，父亲讲了很久他自己的父亲与平江路老宅的往事。',
            'privacy' => 'public',
            'person_ids' => [$personIds['mingyuan']],
        ]);
        FamilyTimelineService::create($owner, $familyId, [
            'title' => '第三次续修家谱',
            'event_date' => '2023-04-05',
            'event_type' => 'genealogy',
            'location' => '江苏苏州',
            'description' => '张宁与林晚根据父亲遗留的手写笔记，重新核对了三代人的生卒与迁徙记录。',
            'privacy' => 'family',
        ]);

        // 数字档案：私密家族内使用 family 可见性，成员（含负责人）可查看与下载。
        $photoArchiveId = ArchiveService::create($owner, $familyId, [
            'title' => '平江路老宅门前合影',
            'description' => '1968 年春节，张德昌一家在老宅门前拍的合影，后排左起为张明远与王秀兰。',
            'archive_type' => 'photo',
            'event_date' => '1968-01-30',
            'location' => '江苏苏州',
            'privacy' => 'family',
        ]);
        self::attachArchiveFile($owner, $photoArchiveId, self::makeImage('demo-family-courtyard.jpg', [206, 198, 180], [110, 102, 90]));
        ArchiveService::linkPerson($owner, $photoArchiveId, $personIds['dechang'], 'subject');
        ArchiveService::linkPerson($owner, $photoArchiveId, $personIds['mingyuan'], 'mentioned');
        ArchiveService::addTag($owner, $photoArchiveId, '老照片');
        ArchiveService::addTag($owner, $photoArchiveId, '春节');

        $letterArchiveId = ArchiveService::create($owner, $familyId, [
            'title' => '张明远家书手稿（1972）',
            'description' => '在西北工作期间写给父亲的几封家书，提到张宁出生与兰州的冬天。',
            'archive_type' => 'letter',
            'event_date' => '1972-05-18',
            'location' => '甘肃兰州',
            'privacy' => 'family',
        ]);
        self::attachArchiveFile($owner, $letterArchiveId, self::makeImage('demo-family-letter.jpg', [221, 212, 195], [140, 126, 108]));
        ArchiveService::linkPerson($owner, $letterArchiveId, $personIds['mingyuan'], 'author');
        ArchiveService::addTag($owner, $letterArchiveId, '家书');

        // 传家宝：关联到合影档案，形成“实物—档案—人物”的闭环。
        HeirloomService::create($owner, $familyId, [
            'name' => '铜壳怀表',
            'era_label' => '约 1930 年代',
            'material' => '黄铜、玻璃',
            'dimensions' => '直径约 5 厘米',
            'current_custodian' => '张宁',
            'provenance' => '张德昌年轻时置办，后传给张明远，现由张宁保管。',
            'story' => '表盖内侧刻着一行小字“守时守心”。父亲说这是爷爷对家里每个人的要求，也是他教书四十年的写照。',
            'privacy' => 'family',
            'archive_id' => $photoArchiveId,
        ]);

        // 数字展馆：公开档案 + 公开事件，发布后小程序展馆页可直接列出。
        $exhibitionId = ExhibitionService::create($owner, $familyId, [
            'title' => '平江路的记忆',
            'description' => '从一张老照片、一次诞辰聚会出发，回看张氏家族在苏州的三代生活。',
            'privacy' => 'public',
            'theme' => 'ink',
        ]);
        ExhibitionService::addItem($owner, $exhibitionId, 'event', $migrationEvent, [
            'section' => '旧影',
            'sort_order' => 0,
            'caption' => '1951 年，爷爷带着全家搬进平江路老宅。',
        ]);
        ExhibitionService::addItem($owner, $exhibitionId, 'event', $birthdayEvent, [
            'section' => '往事',
            'sort_order' => 1,
            'caption' => '父亲的八十岁生日，我们第一次认真听他讲家族的故事。',
        ]);
        ExhibitionService::publish($owner, $exhibitionId);

        // 家族空间已产生真实档案文件，刷新配额占用（容量由家族负责人套餐计费）。
        StorageQuotaService::getQuota('family', $familyId);

        return $familyId;
    }

    /**
     * 通过统一档案存储服务写入演示文件。
     * CLI 下无法构造 is_uploaded_file 为真的 $_FILES，因此走同一服务的“已落盘临时文件”入口
     * （ArchiveStorageService::storeFromPath），MIME 校验、SHA-256、容量预留与 archive_files
     * 元数据仍然全部真实生效。源文件按归档规则被移动，故先复制一份再提交。
     *
     * @param array<string,mixed> $user
     * @param array{disk_path:string,original_name:string,mime:string,size_bytes:int,kind:string} $image
     */
    private static function attachArchiveFile(array $user, int $archiveId, array $image): int
    {
        $source = Storage::absolute($image['disk_path']);
        if ($source === null) {
            throw new \RuntimeException('演示档案图片不可访问');
        }
        $temp = tempnam(sys_get_temp_dir(), 'yxt-demo-');
        if ($temp === false || !copy($source, $temp)) {
            throw new \RuntimeException('无法准备演示档案文件');
        }
        try {
            $stored = ArchiveStorageService::storeFromPath(
                $user,
                $archiveId,
                $temp,
                $image['original_name'],
                'demo:archive:' . $archiveId
            );
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
        return (int) ($stored['id'] ?? 0);
    }

    private static function user(string $email, string $password, string $name): int
    {
        $existing = User::findByEmail($email);
        if ($existing !== null) {
            return (int) $existing['id'];
        }
        $id = User::create($email, $password, $name);
        User::update($id, ['email_verified_at' => date('Y-m-d H:i:s')]);
        return $id;
    }

    /**
     * 生成一张不带文字的低饱和记忆底色图，用于演示。
     *
     * @return array{disk_path:string,original_name:string,mime:string,size_bytes:int,kind:string}
     */
    private static function makeImage(string $name, array $from, array $to): array
    {
        $directory = Storage::uploadsPath('demo');
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('无法创建演示图片目录');
        }

        $path = $directory . '/' . $name;

        if (function_exists('imagecreatetruecolor')) {
            $width = 1200;
            $height = 800;
            $image = imagecreatetruecolor($width, $height);
            for ($y = 0; $y < $height; $y++) {
                $ratio = $y / $height;
                $color = imagecolorallocate(
                    $image,
                    (int) ($from[0] + ($to[0] - $from[0]) * $ratio),
                    (int) ($from[1] + ($to[1] - $from[1]) * $ratio),
                    (int) ($from[2] + ($to[2] - $from[2]) * $ratio)
                );
                imageline($image, 0, $y, $width, $y, $color);
            }

            for ($i = 0; $i < 14; $i++) {
                $alpha = imagecolorallocatealpha($image, 245, 241, 232, random_int(100, 118));
                imagefilledellipse(
                    $image,
                    random_int(100, $width - 100),
                    random_int(80, $height - 80),
                    random_int(120, 420),
                    random_int(120, 320),
                    $alpha
                );
            }

            imagejpeg($image, $path, 84);
            imagedestroy($image);
        } else {
            // 缺少 GD 时退化为一张纯色 JPEG 占位图。
            $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAf/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABBQJ//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPwF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPwF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQAGPwJ//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPyF//9oADAMBAAIAAwAAABD/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/EB//xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAECAQE/EB//xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAE/EB//2Q==');
            file_put_contents($path, $jpeg);
        }

        @chmod($path, 0640);

        return [
            'disk_path' => 'demo/' . $name,
            'original_name' => $name,
            'mime' => 'image/jpeg',
            'size_bytes' => (int) filesize($path),
            'kind' => 'photo',
        ];
    }
}
