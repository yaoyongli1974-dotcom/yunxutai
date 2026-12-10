<?php
$user = auth_user();
$flashMessages = App\Core\Flash::pull();
$pageTitle = $fullTitle ?? page_title((string) ($title ?? ''));
$isNoindex = (bool) ($noindex ?? is_private_path());

$navCurrent = function (string $prefix): string {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    return $path === $prefix || str_starts_with($path, $prefix . '/') || ($prefix !== '/' && str_starts_with($path, $prefix)) ? ' aria-current="page"' : '';
};
$siteLogoUrl = trim((string) config('site.logo_path', '')) !== '' ? url('/site/logo') : '';
// 外观模板：只允许预设值，脏数据回退默认，避免页面丢失样式。
$siteTheme = (string) config('site.theme', 'paper');
$siteTheme = in_array($siteTheme, ['paper', 'celadon', 'dusk', 'night'], true) ? $siteTheme : 'paper';
$siteLayout = (string) config('site.home_layout', 'classic');
$siteLayout = in_array($siteLayout, ['classic', 'gallery', 'timeline'], true) ? $siteLayout : 'classic';
// 移动端地址栏配色跟随模板，避免深色页面顶着亮色顶栏。
$themeColors = ['paper' => '#5d6f55', 'celadon' => '#4a6b63', 'dusk' => '#7a5a3f', 'night' => '#14120e'];
$themeColor = $themeColors[$siteTheme] ?? '#5d6f55';
?>
<!doctype html>
<html lang="zh-CN" data-theme="<?= e($siteTheme) ?>" data-layout="<?= e($siteLayout) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <title><?= e($pageTitle) ?></title>
    <meta name="description" content="<?= e($metaDescription ?? '云叙台——为逝去的亲人建立一座安静的纪念馆。记取来时路，安放未尽言。') ?>">
    <?php if ($isNoindex): ?>
        <meta name="robots" content="noindex, nofollow">
    <?php endif; ?>
<?php
$canonicalUrl = $canonical ?? ($isNoindex ? null : canonical_url());
?>
    <?php if ($canonicalUrl !== null): ?>
        <link rel="canonical" href="<?= e($canonicalUrl) ?>">
    <?php endif; ?>
    <?php
    $shareUrl = $canonicalUrl ?? canonical_url();
    $shareTitle = (string) ($ogTitle ?? $pageTitle);
    $shareDescription = (string) ($ogDescription ?? $metaDescription ?? '云叙台——为逝去的亲人建立一座安静的纪念馆。记取来时路，安放未尽言。');
    $shareImage = (string) ($ogImage ?? ($siteLogoUrl !== '' ? $siteLogoUrl : url('assets/og-cover.png')));
    ?>
    <meta property="og:site_name" content="<?= e((string) config('app.name')) ?>">
    <meta property="og:type" content="<?= e($ogType ?? 'website') ?>">
    <meta property="og:title" content="<?= e($shareTitle) ?>">
    <meta property="og:description" content="<?= e($shareDescription) ?>">
    <meta property="og:url" content="<?= e($shareUrl) ?>">
    <meta property="og:image" content="<?= e($shareImage) ?>">
    <meta property="og:locale" content="zh_CN">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= e($shareTitle) ?>">
    <meta name="twitter:description" content="<?= e($shareDescription) ?>">
    <meta name="twitter:image" content="<?= e($shareImage) ?>">
    <meta name="theme-color" content="<?= e($themeColor) ?>">
    <link rel="manifest" href="<?= e(url('/manifest.json')) ?>">
    <link rel="icon" type="image/svg+xml" href="<?= e(asset('favicon.svg')) ?>">
    <link rel="icon" href="<?= e(url('/favicon.ico')) ?>" sizes="32x32">
    <?php if ($siteLogoUrl !== ''): ?>
        <link rel="icon" href="<?= e($siteLogoUrl) ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('css/themes.css')) ?>">
</head>
<body class="<?= e($bodyClass ?? '') ?>">
<a class="skip-link" href="#main">跳到正文</a>

<header class="site-header">
    <div class="shell site-header__inner">
        <a class="brand" href="<?= e(url('/')) ?>">
            <?php if ($siteLogoUrl !== ''): ?>
                <img class="brand__logo" src="<?= e($siteLogoUrl) ?>" alt="<?= e((string) config('app.name')) ?>">
            <?php else: ?>
                <span class="seal seal--small" aria-hidden="true">叙</span>
            <?php endif; ?>
            <span>
                <span class="brand__name"><?= e((string) config('app.name')) ?></span>
                <span class="brand__tagline"><?= e((string) config('app.tagline')) ?></span>
            </span>
        </a>
        <nav class="site-nav" aria-label="主导航">
            <a href="<?= e(url('/memorials')) ?>"<?= $navCurrent('/memorials') ?>>纪念馆</a>
            <a href="<?= e(url('/services')) ?>"<?= $navCurrent('/services') ?>>纪念服务</a>
            <a href="<?= e(url('/about')) ?>"<?= $navCurrent('/about') ?>>关于</a>
            <?php if ($user !== null): ?>
                <?php
                $unreadNotifications = 0;
                try {
                    $unreadNotifications = \App\Services\NotificationService::unreadCount((int) ($user['id'] ?? 0));
                } catch (\Throwable) {
                    $unreadNotifications = 0;
                }
                ?>
                <span class="site-nav__user"><?= e($user['display_name']) ?></span>
                <a href="<?= e(url('/dashboard')) ?>"<?= $navCurrent('/dashboard') ?>>我的纪念馆</a>
                <a href="<?= e(url('/families')) ?>"<?= $navCurrent('/families') ?>>家族空间</a>
                <?php
                $hasInstitution = false;
                try {
                    $hasInstitution = \App\Services\InstitutionService::forUser((int) ($user['id'] ?? 0)) !== [];
                } catch (\Throwable) {
                    $hasInstitution = false;
                }
                ?>
                <?php if ($hasInstitution): ?>
                    <a href="<?= e(url('/institution')) ?>"<?= $navCurrent('/institution') ?>>机构工作台</a>
                <?php endif; ?>
                <a href="<?= e(url('/notifications')) ?>"<?= $navCurrent('/notifications') ?>>通知<?php if ($unreadNotifications > 0): ?><span class="nav-badge" aria-label="<?= $unreadNotifications ?> 条未读"><?= $unreadNotifications > 99 ? '99+' : $unreadNotifications ?></span><?php endif; ?></a>
                <?php if (($user['role'] ?? '') === 'admin'): ?>
                    <a href="<?= e(url('/admin')) ?>"<?= $navCurrent('/admin') ?>>管理后台</a>
                <?php endif; ?>
                <a href="<?= e(url('/account')) ?>"<?= $navCurrent('/account') ?>>账号设置</a>
                <form class="inline-form" method="post" action="<?= e(url('/logout')) ?>">
                    <?= csrf_field() ?>
                    <button class="link-button" type="submit">退出</button>
                </form>
            <?php else: ?>
                <a href="<?= e(url('/login')) ?>"<?= $navCurrent('/login') ?>>登录</a>
                <a class="button button--small" href="<?= e(url('/register')) ?>">创建纪念馆</a>
            <?php endif; ?>
            <button type="button" class="elder-toggle" data-elder-toggle aria-pressed="false" title="切换适老化大字高对比模式">大字模式</button>
        </nav>
    </div>
</header>

<?php if ($flashMessages !== []): ?>
    <div class="shell flash-stack" role="status" aria-live="polite">
        <?php foreach ($flashMessages as $message): ?>
            <div class="flash flash--<?= e($message['type']) ?>"><?= e($message['message']) ?></div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<main id="main">
    <?= $content ?>
</main>

<?php
$contactName = trim((string) config('site.contact_name', ''));
$contactEmail = trim((string) config('site.contact_email', config('app.support_email', '')));
$contactPhone = trim((string) config('site.contact_phone', ''));
$serviceWechat = trim((string) config('site.service_wechat', ''));
$serviceHours = trim((string) config('site.service_hours', ''));
$operatorName = trim((string) config('site.operator_name', ''));
$operatorAddress = trim((string) config('site.operator_address', ''));
$operationNote = trim((string) config('site.operation_note', ''));
$copyright = trim((string) config('site.copyright', ''));
if ($copyright === '') {
    $copyright = '© ' . date('Y') . ' ' . (string) config('app.name');
}
$hasContact = $contactName !== '' || $contactEmail !== '' || $contactPhone !== '' || $serviceWechat !== '' || $serviceHours !== '';
?>
<footer class="site-footer">
    <div class="shell site-footer__inner">
        <div class="site-footer__brand-col">
            <p class="site-footer__brand">
                <?php if ($siteLogoUrl !== ''): ?>
                    <img class="site-footer__logo" src="<?= e($siteLogoUrl) ?>" alt="<?= e((string) config('app.name')) ?>">
                <?php else: ?>
                    <span class="seal seal--small" aria-hidden="true">叙</span>
                <?php endif; ?>
                <?= e((string) config('app.name')) ?>
            </p>
            <p class="site-footer__tagline"><?= e((string) config('app.tagline')) ?></p>
            <span class="site-footer__version">v<?= e(ltrim((string) config('app.version'), 'v')) ?></span>
        </div>
        <nav class="site-footer__group" aria-label="站点导航">
            <p class="site-footer__group-title">站点</p>
            <a href="<?= e(url('/memorials')) ?>">纪念馆</a>
            <a href="<?= e(url('/services')) ?>">纪念服务</a>
            <a href="<?= e(url('/about')) ?>">关于我们</a>
        </nav>
        <nav class="site-footer__group" aria-label="条款与数据">
            <p class="site-footer__group-title">条款与数据</p>
            <a href="<?= e(url('/privacy')) ?>">隐私与数据保护</a>
            <a href="<?= e(url('/terms')) ?>">服务条款</a>
            <a href="<?= e(url('/about')) ?>#reporting">投诉与举报</a>
        </nav>
        <div class="site-footer__group">
            <?php if ($hasContact): ?>
                <p class="site-footer__group-title">联系与客服</p>
                <p class="site-footer__lines">
                    <?php if ($contactName !== ''): ?><span>联系人：<?= e($contactName) ?></span><?php endif; ?>
                    <?php if ($contactPhone !== ''): ?><span>电话：<a href="tel:<?= e((string) preg_replace('/[^0-9+]/', '', $contactPhone)) ?>"><?= e($contactPhone) ?></a></span><?php endif; ?>
                    <?php if ($contactEmail !== ''): ?><span>邮箱：<a href="mailto:<?= e($contactEmail) ?>"><?= e($contactEmail) ?></a></span><?php endif; ?>
                    <?php if ($serviceWechat !== ''): ?><span>客服微信：<?= e($serviceWechat) ?></span><?php endif; ?>
                    <?php if ($serviceHours !== ''): ?><span>服务时间：<?= e($serviceHours) ?></span><?php endif; ?>
                </p>
            <?php endif; ?>
            <?php if ($operatorName !== '' || $operatorAddress !== ''): ?>
                <p class="site-footer__group-title site-footer__group-title--sub">运营信息</p>
                <p class="site-footer__lines">
                    <?php if ($operatorName !== ''): ?><span>运营主体：<?= e($operatorName) ?></span><?php endif; ?>
                    <?php if ($operatorAddress !== ''): ?><span>地址：<?= e($operatorAddress) ?></span><?php endif; ?>
                </p>
            <?php endif; ?>
        </div>
    </div>
    <div class="shell site-footer__note">
        <div class="site-footer__note-main">
            <?php if ($operationNote !== ''): ?>
                <p class="site-footer__operation-note"><?= nl2br(e($operationNote)) ?></p>
            <?php endif; ?>
            <p>平台尊重逝者与亲属的隐私。纪念馆内容由创建者与协作者维护，公开范围由馆主选择；对不实或违规内容，各纪念馆页面均设有投诉举报入口。平台不设香火排行榜，不销售虚拟祭品。</p>
        </div>
        <?php
        $icpNumber = trim((string) config('site.icp_number', config('app.icp_number', '')));
        $psbNumber = trim((string) config('site.psb_number', config('app.psb_number', '')));
        $psbCode = trim((string) config('site.psb_code', config('app.psb_code', '')));
        ?>
        <div class="site-footer__note-meta">
            <?php if ($icpNumber !== '' || $psbNumber !== ''): ?>
                <p class="site-footer__beian">
                    <?php if ($icpNumber !== ''): ?>
                        <a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener noreferrer"><?= e($icpNumber) ?></a>
                    <?php endif; ?>
                    <?php if ($psbNumber !== ''): ?>
                        <?php if ($psbCode !== ''): ?>
                            <a href="https://beian.mps.gov.cn/#/query/webSearch?code=<?= e(rawurlencode($psbCode)) ?>" target="_blank" rel="noopener noreferrer"><?= e($psbNumber) ?></a>
                        <?php else: ?>
                            <span><?= e($psbNumber) ?></span>
                        <?php endif; ?>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
            <p class="site-footer__copyright"><?= e($copyright) ?></p>
        </div>
    </div>
</footer>

<script src="<?= e(asset('js/app.js')) ?>" defer></script>
</body>
</html>
