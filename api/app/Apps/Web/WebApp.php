<?php
/**
 * @file WebApp.php
 * @path app/Apps/Web/WebApp.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manifest of the web application (public website, inquiries, job applications) -
 * everything the core needs to know about it. Registered in config/apps.php.
 * @dependencies AppManifest; WebBaseDataSeeder, WebRetentionSource, WebAgendaSource, WebLog,
 *   WebContentLanguages + I18nText (texts of a deleted language), CheckWebActive, the Web models
 *   with attachments and WebJob (sitemap).
 */

namespace App\Apps\Web;

use App\Apps\Web\Console\DemoWebDataCommand;
use App\Apps\Web\Console\KbPlatformContentCommand;
use App\Apps\Web\Http\Middleware\CheckWebActive;
use App\Apps\Web\Services\WebDashboardSource;
use App\Apps\Web\Services\WebAgendaSource;
use App\Apps\Web\Services\WebContentMissing;
use App\Apps\Web\Services\WebNotificationSource;
use App\Apps\Web\Services\WebRetentionSource;
use App\Apps\Web\Models\WebJob;
use App\Apps\Web\Models\WebReference;
use App\Apps\Web\Models\WebJobApplication;
use App\Apps\Web\Models\WebLog;
use App\Apps\Web\Models\WebRawRequestCommission;
use App\Apps\Web\Models\WebSiteSetting;
use App\Support\Apps\AppAvailability;
use App\Support\Apps\AppManifest;
use App\Support\Uploads\AttachmentPolicy;
use App\Apps\Web\Support\WebContentLanguages;
use App\Apps\Web\Support\RawRequestEmailTemplate;
use App\Support\I18n\I18nText;
use App\Apps\Web\Database\Seeders\WebBaseDataSeeder;
use App\Support\History\HistoryType;

final class WebApp extends AppManifest
{
    /** @description Upload profile of the inquiries (WebRawRequestCommission) - contact form and admin. */
    public const UPLOAD_RAW_REQUEST_COMMISSION = 'raw_request_commission';

    /** @description Upload profile of the CV of a job application (WebJobApplication) - one file. */
    public const UPLOAD_JOB_APPLICATION = 'job_application';

    /**
     * @description Upload profiles of the web (AppManifest::uploadProfiles()) - also read as
     *   constants by the FormRequests (count / total size limits).
     */
    public const UPLOAD_PROFILES = [
        self::UPLOAD_RAW_REQUEST_COMMISSION => [
            'extensions' => AttachmentPolicy::MATERIAL_EXTENSIONS, 'max_files' => 10, 'max_file_kb' => 20480, 'max_total_bytes' => 50 * 1024 * 1024,
        ],
        self::UPLOAD_JOB_APPLICATION => [
            'extensions' => ['pdf', 'doc', 'docx', 'odt', 'pages', 'rtf', 'txt', 'jpg', 'jpeg', 'png', 'heic', 'heif', 'zip', 'rar', '7z'],
            'max_files' => 1, 'max_file_kb' => 20480, 'max_total_bytes' => null,
        ],
    ];

    /** @description See AppManifest::id(). */
    public function id(): string
    {
        return 'web';
    }

    /** @description See AppManifest::tabPermission(). */
    public function tabPermission(): string
    {
        return 'view-web';
    }

    /** @description See AppManifest::logModel(). */
    public function logModel(): string
    {
        return WebLog::class;
    }

    /**
     * @description See AppManifest::middlewareAliases(). `web.active` = the public website
     *   answers 503 while the web is in maintenance mode.
     */
    public function middlewareAliases(): array
    {
        return ['web.active' => CheckWebActive::class];
    }

    /** @description See AppManifest::baseDataSeeders(). */
    public function baseDataSeeders(): array
    {
        return [WebBaseDataSeeder::class];
    }

    /**
     * @description See AppManifest::historyModels() - job applications and requests from the website (their details) (issue #82).
     * @return array<string, HistoryType>
     */
    public function historyModels(): array
    {
        return [
            'web_job_application'        => HistoryType::record(WebJobApplication::class, 'web-job-applications-view'),
            'web_raw_request_commission' => HistoryType::record(WebRawRequestCommission::class, 'web-user-requests-view'),
        ];
    }

    /** @description See AppManifest::retentionSources(). */
    public function retentionSources(): array
    {
        return [WebRetentionSource::class];
    }

    /** @description See AppManifest::agendaSources(). */
    public function agendaSources(): array
    {
        return [WebAgendaSource::class];
    }

    /**
     * @description See AppManifest::commands() - the demo data for a visual check (local installation
     *   only) and the replacement of the knowledge base with the platform content.
     */
    public function commands(): array
    {
        return [DemoWebDataCommand::class, KbPlatformContentCommand::class];
    }

    /** @description See AppManifest::dashboardSources() - the metrics and the attention of the dashboard. */
    public function dashboardSources(): array
    {
        return [WebDashboardSource::class];
    }

    /** @description See AppManifest::dashboardPermission(). */
    public function dashboardPermission(): ?string
    {
        return 'web-view-dashboard';
    }

    /** @description See AppManifest::notificationSources(). */
    public function notificationSources(): array
    {
        return [WebNotificationSource::class];
    }

    /**
     * @description See AppManifest::notificationModels() - new / changed records of the kinds of
     *   the menu (instant updates).
     */
    public function notificationModels(): array
    {
        return [WebRawRequestCommission::class, WebJobApplication::class];
    }

    /** @description See AppManifest::availabilityModels() - the maintenance switch of the application. */
    public function availabilityModels(): array
    {
        return [WebSiteSetting::class];
    }

    /** @description See AppManifest::uploadProfiles(). */
    public function uploadProfiles(): array
    {
        return self::UPLOAD_PROFILES;
    }

    /** @description See AppManifest::uploadFolders() - the ATTACHMENT_FOLDER / CV_FOLDER of the controllers. */
    public function uploadFolders(): array
    {
        return [
            'web/cv_files',
            'web/raw_request_commissions',
        ];
    }

    /** @description See AppManifest::morphMap(). */
    public function morphMap(): array
    {
        return [
            'job_application'        => WebJobApplication::class,
            'raw_request_commission' => WebRawRequestCommission::class,
        ];
    }

    /** @description See AppManifest::translationPermission(). */
    public function translationPermission(): ?string
    {
        return 'web-edit-website-update';
    }

    /**
     * @description Media of the website the admin may change (Texts of the website → Media, the
     *   visual editor) - see AppManifest::mediaSlots(). `default` = the asset the page shows
     *   without an upload (erp/src/assets); `width` × `height` = the shape of the place; `crop` =
     *   the part of an image of another shape the page keeps (the hero: its top).
     */
    public const MEDIA_SLOTS = [
        // a screenshot of the administration: lossless (sharp text), 2720 = the 1360 px frame on a 2x screen
        'home.hero' => ['type' => 'image', 'page' => 'home', 'width' => 1600, 'height' => 971, 'widths' => [800, 1600, 2720], 'crop' => 'top', 'lossless' => true, 'default' => 'assets/images/home/dashboard_sc_desktop-1600.webp'],
        // the frame of the story images is 3:4, at most 260 px wide (780 px = 3× for sharp phones)
        'home.story_1' => ['type' => 'image', 'page' => 'home', 'width' => 780, 'height' => 1040, 'widths' => [400, 780], 'default' => 'assets/images/home/graphs_1.png'],
        'home.story_2' => ['type' => 'image', 'page' => 'home', 'width' => 780, 'height' => 1040, 'widths' => [400, 780], 'default' => 'assets/images/home/stats_1.png'],
        'home.demo_video' => ['type' => 'video', 'page' => 'home', 'width' => 1280, 'height' => 720, 'default' => null],
        // the admin screenshot of the Services hero (over the code card; by default the dark Shop overview)
        'services.hero' => ['type' => 'image', 'page' => 'services', 'width' => 1600, 'height' => 971, 'widths' => [800, 1600], 'crop' => 'top', 'lossless' => true, 'default' => 'assets/images/services/services-hero-shop-1600.webp'],
        'services.main' => ['type' => 'image', 'page' => 'services', 'width' => 1600, 'height' => 700, 'widths' => [800, 1600], 'default' => 'assets/images/services/services-main.svg'],
        // the illustrations of the 5 cooperation steps and of the 8 development steps (320:280, shown 220 px wide; 640 = 2x / 3x on phones)
        'services.cooperation_1' => ['type' => 'image', 'page' => 'services', 'width' => 640, 'height' => 560, 'widths' => [320, 640], 'default' => 'assets/images/services/cooperation/step-1.svg'],
        'services.cooperation_2' => ['type' => 'image', 'page' => 'services', 'width' => 640, 'height' => 560, 'widths' => [320, 640], 'default' => 'assets/images/services/cooperation/step-2.svg'],
        'services.cooperation_3' => ['type' => 'image', 'page' => 'services', 'width' => 640, 'height' => 560, 'widths' => [320, 640], 'default' => 'assets/images/services/cooperation/step-3.svg'],
        'services.cooperation_4' => ['type' => 'image', 'page' => 'services', 'width' => 640, 'height' => 560, 'widths' => [320, 640], 'default' => 'assets/images/services/cooperation/step-4.svg'],
        'services.cooperation_5' => ['type' => 'image', 'page' => 'services', 'width' => 640, 'height' => 560, 'widths' => [320, 640], 'default' => 'assets/images/services/cooperation/step-5.svg'],
        'services.step_1' => ['type' => 'image', 'page' => 'services', 'width' => 640, 'height' => 560, 'widths' => [320, 640], 'default' => 'assets/images/services/steps/step-1.svg'],
        'services.step_2' => ['type' => 'image', 'page' => 'services', 'width' => 640, 'height' => 560, 'widths' => [320, 640], 'default' => 'assets/images/services/steps/step-2.svg'],
        'services.step_3' => ['type' => 'image', 'page' => 'services', 'width' => 640, 'height' => 560, 'widths' => [320, 640], 'default' => 'assets/images/services/steps/step-3.svg'],
        'services.step_4' => ['type' => 'image', 'page' => 'services', 'width' => 640, 'height' => 560, 'widths' => [320, 640], 'default' => 'assets/images/services/steps/step-4.svg'],
        'services.step_5' => ['type' => 'image', 'page' => 'services', 'width' => 640, 'height' => 560, 'widths' => [320, 640], 'default' => 'assets/images/services/steps/step-5.svg'],
        'services.step_6' => ['type' => 'image', 'page' => 'services', 'width' => 640, 'height' => 560, 'widths' => [320, 640], 'default' => 'assets/images/services/steps/step-6.svg'],
        'services.step_7' => ['type' => 'image', 'page' => 'services', 'width' => 640, 'height' => 560, 'widths' => [320, 640], 'default' => 'assets/images/services/steps/step-7.svg'],
        'services.step_8' => ['type' => 'image', 'page' => 'services', 'width' => 640, 'height' => 560, 'widths' => [320, 640], 'default' => 'assets/images/services/steps/step-8.svg'],
        // About us: the picture beside "Kdo jsme" (4:3) - a plain yellow placeholder until a photo is uploaded
        'about.story' => ['type' => 'image', 'page' => 'about', 'width' => 1200, 'height' => 900, 'widths' => [600, 1200], 'default' => 'assets/images/about/about-story.svg'],
        // About us: one picture beside each of the 3 services of "Co děláme" (4:3, yellow placeholder)
        'about.service_1' => ['type' => 'image', 'page' => 'about', 'width' => 1200, 'height' => 900, 'widths' => [600, 1200], 'default' => 'assets/images/about/about-service-1.svg'],
        'about.service_2' => ['type' => 'image', 'page' => 'about', 'width' => 1200, 'height' => 900, 'widths' => [600, 1200], 'default' => 'assets/images/about/about-service-2.svg'],
        'about.service_3' => ['type' => 'image', 'page' => 'about', 'width' => 1200, 'height' => 900, 'widths' => [600, 1200], 'default' => 'assets/images/about/about-service-3.svg'],
    ];

    /** @description See AppManifest::mediaSlots(). */
    public function mediaSlots(): array
    {
        return self::MEDIA_SLOTS;
    }

    /**
     * @description See AppManifest::embedPages() - the pages of the website where the parts of other
     *   applications (e.g. the reservation form) may be placed at the end (Texty webu → Vložené prvky).
     * @return array<string, array<string, string>>
     */
    public function embedPages(): array
    {
        return [
            'home' => ['cz' => 'Úvod', 'en' => 'Home'],
            'services' => ['cz' => 'Služby', 'en' => 'Services'],
            'references' => ['cz' => 'Reference', 'en' => 'References'],
            'about-us' => ['cz' => 'O nás', 'en' => 'About us'],
            'contact' => ['cz' => 'Kontakt', 'en' => 'Contact'],
            'faq' => ['cz' => 'Časté dotazy', 'en' => 'FAQ'],
            'knowledge-base' => ['cz' => 'Znalostní báze', 'en' => 'Knowledge base'],
            'jobs' => ['cz' => 'Kariéra', 'en' => 'Careers'],
        ];
    }

    /** @description See AppManifest::embedPermissions() - the permissions of the Texts of the website. */
    public function embedPermissions(): ?array
    {
        return ['view' => 'web-edit-website-view', 'update' => 'web-edit-website-update'];
    }

    /** @description See AppManifest::mediaPermissions() - the permissions of the Texts of the website. */
    public function mediaPermissions(): ?array
    {
        return ['view' => 'web-edit-website-view', 'update' => 'web-edit-website-update'];
    }

    /**
     * @description See AppManifest::languageDeleted() - FAQ, jobs, references and knowledge base
     *   texts and the texts of the inquiry confirmation e-mail (the page titles are removed by the core).
     */
    public function languageDeleted(string $code): void
    {
        WebContentLanguages::forget($code);
        $settings = WebSiteSetting::query()->first();
        if ($settings) {
            I18nText::forget($settings, self::EMAIL_TEXT_COLUMNS, $code);
        }
    }

    /**
     * @description See AppManifest::hiddenTextKeys() - the copyright line of the footer switched
     *   off on the texts page (WebSiteSetting.show_footer_copyright) is not counted as missing.
     * @return array<int, string>
     */
    public function hiddenTextKeys(): array
    {
        $settings = WebSiteSetting::query()->first();

        return $settings && !$settings->show_footer_copyright ? ['footer.copyright_text'] : [];
    }

    /**
     * @description See AppManifest::contentMissing() - FAQ, positions, references and knowledge
     *   base records missing a text in the language, and the empty texts of the inquiry
     *   confirmation e-mail (`inquiry_email` - the customer would get Czech in their place).
     */
    public function contentMissing(string $code): array
    {
        $email = count(RawRequestEmailTemplate::missingIn(WebSiteSetting::query()->first() ?? new \stdClass(), strtolower($code)));

        return array_filter(WebContentMissing::counts([$code]) + ['inquiry_email' => $email]);
    }

    /** @description Texts of the inquiry confirmation e-mail stored per language (web settings). */
    private const EMAIL_TEXT_COLUMNS = ['raw_request_email_subject_i18n', 'raw_request_email_title_i18n',
        'raw_request_email_intro_i18n', 'raw_request_email_outro_i18n', 'raw_request_email_labels_i18n'];

    /** @description See AppManifest::servesSiteRoot() - the website is the home page of the domain. */
    public function servesSiteRoot(): bool
    {
        return true;
    }

    /**
     * @description See AppManifest::sitemapPaths() - the pages of the website (routes of
     *   erp/src/app/apps/web/public/web-public.routes.ts), every position and every case study shown on it.
     * @return array<int, string>
     */
    public function sitemapPaths(): array
    {
        $pages = ['/', '/services', '/about-us', '/references', '/jobs', '/faq', '/knowledge-base', '/contact',
            '/privacy-policy', '/tos', '/cookies-policy'];
        $jobs = WebJob::query()->where('is_active', true)->orderBy('sort_order')->pluck('slug')
            ->filter(fn ($slug) => is_string($slug) && $slug !== '')
            ->map(fn (string $slug) => '/jobs/' . rawurlencode($slug));

        // the case study of every shown reference
        $references = WebReference::query()->where('is_active', true)->orderBy('sort_order')->pluck('slug')
            ->filter(fn ($slug) => is_string($slug) && $slug !== '')
            ->map(fn (string $slug) => '/references/' . rawurlencode($slug));

        return array_values(array_merge($pages, $jobs->all(), $references->all()));
    }

    /** @description See AppManifest::availability() - the switch of the public web (web/settings). */
    public function availability(): AppAvailability
    {
        $settings = WebSiteSetting::query()->first();

        return new AppAvailability((bool) ($settings->is_web_active ?? true), $settings?->web_maintenance_message);
    }

    /**
     * @description See AppManifest::sensitivePermissions() - logs (IP addresses) and records with
     *   personal data of visitors / customers.
     * @return array<int, string>
     */
    public function sensitivePermissions(): array
    {
        return ['web-view-web-logs', 'web-job-applications-view', 'web-user-requests-view'];
    }
}
