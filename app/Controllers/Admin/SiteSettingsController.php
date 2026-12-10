<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\Storage;
use App\Core\View;

/**
 * 管理后台 · 站点基础信息设置。
 *
 * 站点名称、副标题、Logo、备案、联系客服与运营主体统一写入 platform_settings，
 * 前端通过 config('site.*') 读取，品牌与备案同时映射回 app.* 兼容既有页面。
 */
final class SiteSettingsController
{
    private const TEXT_LIMITS = [
        'name' => 80,
        'tagline' => 120,
        'icp_number' => 60,
        'psb_number' => 60,
        'psb_code' => 40,
        'contact_name' => 60,
        'contact_phone' => 40,
        'service_wechat' => 80,
        'service_hours' => 120,
        'operator_name' => 120,
        'operator_address' => 200,
        'operation_note' => 2000,
        'copyright' => 120,
        'hero_eyebrow' => 40,
        'hero_title' => 80,
        'hero_lead' => 400,
    ];

    /** 外观模板：仅允许预设值，未知值不落库。 */
    private const THEME_OPTIONS = [
        'paper' => [
            'label' => '宣纸墨',
            'desc' => '宣纸暖白、墨色与苔绿，庄重安静（默认）',
            'swatch' => ['#f7f3ea', '#272119', '#5d6f55'],
        ],
        'celadon' => [
            'label' => '青瓷',
            'desc' => '冷调灰绿与青瓷色，清透克制',
            'swatch' => ['#f2f5f2', '#1e2a28', '#4a6b63'],
        ],
        'dusk' => [
            'label' => '暮山',
            'desc' => '暖褐与赭石，怀旧、偏黄昏',
            'swatch' => ['#f6efe4', '#2b241c', '#7a5a3f'],
        ],
        'night' => [
            'label' => '夜读',
            'desc' => '深色底、暖灰字，适合夜间与长文阅读',
            'swatch' => ['#14120e', '#ebe2d3', '#93b585'],
        ],
    ];

    /** 首页版式：classic=纯文字首屏，gallery=照片首屏 + 相纸卡片。 */
    private const LAYOUT_OPTIONS = [
        'classic' => [
            'label' => '经典',
            'desc' => '纯文字首屏，克制留白（默认）',
        ],
        'gallery' => [
            'label' => '影像',
            'desc' => '首屏展示纪念馆照片，卡片改为相纸质感',
        ],
        'timeline' => [
            'label' => '时间轴',
            'desc' => '首屏沿时间轴展示一位逝者的生平大事，适合家族史与传记类内容',
        ],
    ];

    public function index(Request $request): Response
    {
        $this->guard();

        return View::render('admin/site-settings', array_merge($this->viewData(), [
            'errors' => [],
            'old' => [],
        ]));
    }

    public function save(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();

        $post = $request->post;
        $oldLogo = trim((string) config('site.logo_path', ''));
        $text = static fn (string $key): string => trim((string) ($post[$key] ?? ''));
        $errors = [];

        $values = [];
        foreach (self::TEXT_LIMITS as $key => $limit) {
            $value = $text($key);
            if (mb_strlen($value) > $limit) {
                $errors[$key] = '内容过长，最多 ' . $limit . ' 个字符。';
            }
            $values[$key] = $value;
        }

        if ($values['name'] === '') {
            $errors['name'] = '网站名称不能为空。';
        }

        if ($values['hero_title'] === '') {
            $errors['hero_title'] = '首屏主标题不能为空；想恢复默认文案，可在输入框里填回原来的两行。';
        }

        $contactEmail = $text('contact_email');
        if ($contactEmail !== '' && (filter_var($contactEmail, FILTER_VALIDATE_EMAIL) === false || mb_strlen($contactEmail) > 190)) {
            $errors['contact_email'] = '请输入有效的联系邮箱。';
        }
        $values['contact_email'] = $contactEmail;

        $phone = $values['contact_phone'];
        if ($phone !== '' && preg_match('/^[0-9+\-()（）\s]{3,40}$/u', $phone) !== 1) {
            $errors['contact_phone'] = '联系电话只能包含数字、空格、括号、加号和短横线。';
        }

        $psbCode = $values['psb_code'];
        if ($psbCode !== '' && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $psbCode) !== 1) {
            $errors['psb_code'] = '公安备案编号只能包含字母、数字、下划线和短横线。';
        }

        $theme = trim((string) ($post['theme'] ?? ''));
        if (!array_key_exists($theme, self::THEME_OPTIONS)) {
            $errors['theme'] = '请选择有效的外观模板。';
            $theme = (string) config('site.theme', 'paper');
        }
        $values['theme'] = $theme;

        $homeLayout = trim((string) ($post['home_layout'] ?? ''));
        if (!array_key_exists($homeLayout, self::LAYOUT_OPTIONS)) {
            $errors['home_layout'] = '请选择有效的首页版式。';
            $homeLayout = (string) config('site.home_layout', 'classic');
        }
        $values['home_layout'] = $homeLayout;

        $clearLogo = isset($post['clear_logo']) && (string) $post['clear_logo'] === '1';
        $newLogo = null;
        $logoFile = $request->file('logo');
        if ($logoFile !== null) {
            try {
                $newLogo = Storage::storeUpload($logoFile, 'photo');
            } catch (HttpException $e) {
                $errors['logo'] = $e->getMessage();
            } catch (\Throwable) {
                $errors['logo'] = 'Logo 上传失败，请重试。';
            }
        }

        if ($errors !== []) {
            if ($newLogo !== null) {
                Storage::delete((string) $newLogo['disk_path']);
            }

            return View::render('admin/site-settings', array_merge($this->viewData(), [
                'errors' => $errors,
                'old' => $values,
            ]), 'layout', 422);
        }

        foreach ($values as $key => $value) {
            Settings::set('site.' . $key, $value);
        }

        if ($newLogo !== null) {
            Settings::set('site.logo_path', (string) $newLogo['disk_path']);
            Settings::set('site.logo_mime', (string) $newLogo['mime']);
            if ($oldLogo !== '' && $oldLogo !== (string) $newLogo['disk_path']) {
                Storage::delete($oldLogo);
            }
        } elseif ($clearLogo) {
            Settings::set('site.logo_path', null);
            Settings::set('site.logo_mime', null);
            if ($oldLogo !== '') {
                Storage::delete($oldLogo);
            }
        }

        Audit::log('admin.site_settings_updated', 'platform_settings', null, [
            'fields' => array_keys($values),
            'logo_changed' => $newLogo !== null,
            'logo_cleared' => $clearLogo && $newLogo === null,
        ]);
        Flash::success('站点基础信息已保存。');

        return Response::redirect('/admin/site-settings');
    }

    /**
     * @return array<string,mixed>
     */
    private function viewData(): array
    {
        $logoPath = trim((string) config('site.logo_path', ''));

        return [
            'title' => '站点基础信息',
            'noindex' => true,
            'active' => 'site-settings',
            'cfg' => [
                'name' => (string) config('site.name', config('app.name', '云叙台')),
                'tagline' => (string) config('site.tagline', config('app.tagline', '')),
                'logo_path' => $logoPath,
                'logo_url' => $logoPath !== '' ? url('/site/logo') : '',
                'icp_number' => (string) config('site.icp_number', config('app.icp_number', '')),
                'psb_number' => (string) config('site.psb_number', config('app.psb_number', '')),
                'psb_code' => (string) config('site.psb_code', config('app.psb_code', '')),
                'contact_name' => (string) config('site.contact_name', ''),
                'contact_email' => (string) config('site.contact_email', config('app.support_email', '')),
                'contact_phone' => (string) config('site.contact_phone', ''),
                'service_wechat' => (string) config('site.service_wechat', ''),
                'service_hours' => (string) config('site.service_hours', ''),
                'operator_name' => (string) config('site.operator_name', ''),
                'operator_address' => (string) config('site.operator_address', ''),
                'operation_note' => (string) config('site.operation_note', ''),
                'copyright' => (string) config('site.copyright', ''),
                'theme' => $this->theme(),
                'home_layout' => $this->homeLayout(),
                'hero_eyebrow' => (string) config('site.hero_eyebrow', ''),
                'hero_title' => (string) config('site.hero_title', ''),
                'hero_lead' => (string) config('site.hero_lead', ''),
            ],
            'themeOptions' => self::THEME_OPTIONS,
            'layoutOptions' => self::LAYOUT_OPTIONS,
        ];
    }

    /** 已存主题的防御性读取：非法值回退 paper，避免异常数据让页面丢失样式。 */
    private function theme(): string
    {
        $theme = trim((string) config('site.theme', 'paper'));
        return array_key_exists($theme, self::THEME_OPTIONS) ? $theme : 'paper';
    }

    private function homeLayout(): string
    {
        $layout = trim((string) config('site.home_layout', 'classic'));
        return array_key_exists($layout, self::LAYOUT_OPTIONS) ? $layout : 'classic';
    }

    private function guard(): void
    {
        if (!Auth::isAdmin()) {
            throw new HttpException(403, '无权访问');
        }
    }
}
