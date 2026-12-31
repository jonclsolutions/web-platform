<?php

/**
 * @file DatabaseSetupTest.php
 * @path api/tests/Integration/DatabaseSetupTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Tests of the database setup of a new installation (2026-10-30):
 *   `db:create-if-missing` (database created only when missing, invalid settings refused, no
 *   privilege reported), `security:create-sysadmin` (first production sysadmin: validated input,
 *   hidden password typed twice, activated account with the sysadmin role, e-mail exception of
 *   the access policy, core log, `--if-none`) and DevelopmentSeeder (local test account, allowed
 *   test domain, test roles; local only, never overwrites), BaseDataSeeder (permissions, protected
 *   sysadmin role with all of them, page titles, document types, settings rows; only adds) and
 *   DatabaseSeeder (development data only in APP_ENV=local).
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers); a PDO mock for the MySQL server.
 */

namespace Tests\Integration;

use App\Console\Commands\CreateDatabaseCommand;
use App\Models\Core\CoreEmailAccessRule;
use App\Models\Core\CorePermission;
use App\Models\Core\CoreRole;
use App\Models\User;
use App\Support\Apps\AppRegistry;
use App\Models\Legal\DocumentSection;
use App\Models\Legal\DocumentType;
use App\Models\Legal\DocumentVersion;
use App\Models\Legal\SiteSetting;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Booking\Models\BookingSetting;
use App\Apps\ProjectPortal\Models\ProjectPortalSetting;
use App\Apps\Web\Models\WebSiteSetting;
use Database\Seeders\BaseDataSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevelopmentSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Tests\TestCase;

/**
 * @description db:create-if-missing, security:create-sysadmin, DevelopmentSeeder.
 */
class DatabaseSetupTest extends TestCase
{
    /** Current fake server connection of db:create-if-missing (changed per scenario). */
    private ?\Closure $connect = null;

    /**
     * @description Makes db:create-if-missing use the given server connection. The command is
     *   bound once (Artisan keeps the resolved instance) and asks this test for the connection.
     * @param \Closure(array<string, mixed>): PDO $connect Returns the PDO (or throws).
     * @return void
     */
    private function fakeServer(\Closure $connect): void
    {
        $first = $this->connect === null;
        $this->connect = $connect;
        if (!$first) {
            return;
        }
        $test = $this;
        $this->app->instance(CreateDatabaseCommand::class, new class($test) extends CreateDatabaseCommand {
            public function __construct(private DatabaseSetupTest $test)
            {
                parent::__construct();
            }

            protected function connectToServer(array $config): PDO
            {
                return $this->test->connectFake($config);
            }
        });
    }

    /**
     * @description Server connection of the fake command (see fakeServer()).
     * @param array<string, mixed> $config Connection settings.
     * @return PDO
     */
    public function connectFake(array $config): PDO
    {
        return ($this->connect)($config);
    }

    /**
     * @description A MySQL connection named `fake` with the given database name.
     * @param string $database DB_DATABASE.
     * @return void
     */
    private function fakeConnection(string $database): void
    {
        config(['database.connections.fake' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306, 'database' => $database, 'username' => 'root', 'password' => 'p4ss']]);
    }

    /**
     * @description PDO mock: `SELECT … SCHEMATA` answers $exists, `exec` records the statement
     *   or throws when $createFails.
     * @param bool $exists Whether the database exists.
     * @param bool $createFails Whether CREATE DATABASE fails (no privilege).
     * @param array<int, string> $executed Receives the executed statements.
     * @return PDO
     */
    private function pdo(bool $exists, bool $createFails = false, array &$executed = []): PDO
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('fetchColumn')->willReturn($exists ? 1 : false);
        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturn($statement);
        $pdo->method('exec')->willReturnCallback(function (string $sql) use (&$executed, $createFails) {
            if ($createFails) {
                throw new PDOException('Access denied to database');
            }
            $executed[] = $sql;
            return 1;
        });
        return $pdo;
    }

    /**
     * @description Settings that cannot be used are refused before connecting; the SQLite
     *   connection of the tests has nothing to create.
     * @input --connection=missing; default connection (sqlite); fake mysql with DB name 'bad-name;'.
     * @output exit 1 "Unknown database connection: missing"; exit 0 "… uses the driver 'sqlite' -
     *   nothing to create."; exit 1 "Invalid database name …" (no connection attempt).
     */
    public function test_create_database_refuses_unusable_settings(): void
    {
        $this->fakeServer(fn () => $this->fail('must not connect'));

        $this->artisan('db:create-if-missing', ['--connection' => 'missing'])
            ->expectsOutput('Unknown database connection: missing')->assertExitCode(1);
        $this->artisan('db:create-if-missing')
            ->expectsOutputToContain("uses the driver 'sqlite' - nothing to create.")->assertExitCode(0);

        $this->fakeConnection('bad-name;');
        $this->artisan('db:create-if-missing', ['--connection' => 'fake'])
            ->expectsOutputToContain("Invalid database name 'bad-name;'")->assertExitCode(1);
    }

    /**
     * @description The database is created only when missing, with utf8mb4_unicode_ci; an
     *   existing one is left alone; no connection and no privilege are reported (no password).
     * @input fake mysql `shop_db`: missing; exists; connection error; CREATE fails.
     * @output CREATE DATABASE `shop_db` … utf8mb4_unicode_ci, exit 0; "already exists", exit 0,
     *   nothing executed; exit 1 "Cannot connect …"; exit 1 "could not be created" + hosting hint.
     */
    public function test_create_database_creates_only_a_missing_database(): void
    {
        $this->fakeConnection('shop_db');
        $seen = null;
        $executed = [];
        $this->fakeServer(function (array $config) use (&$seen, &$executed) {
            $seen = $config;
            return $this->pdo(false, false, $executed);
        });
        $this->artisan('db:create-if-missing', ['--connection' => 'fake'])
            ->expectsOutput('Database shop_db created (utf8mb4_unicode_ci).')->assertExitCode(0);
        $this->assertSame(['CREATE DATABASE `shop_db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'], $executed);
        $this->assertSame('shop_db', $seen['database']);

        $executed = [];
        $this->fakeServer(fn () => $this->pdo(true, false, $executed));
        $this->artisan('db:create-if-missing', ['--connection' => 'fake'])
            ->expectsOutput('Database shop_db already exists - left unchanged.')->assertExitCode(0);
        $this->assertSame([], $executed);

        $this->fakeServer(fn () => throw new PDOException('Connection refused'));
        $this->artisan('db:create-if-missing', ['--connection' => 'fake'])
            ->expectsOutput('Cannot connect to the database server: Connection refused')
            ->doesntExpectOutputToContain('p4ss')->assertExitCode(1);

        $this->fakeServer(fn () => $this->pdo(false, true));
        $this->artisan('db:create-if-missing', ['--connection' => 'fake'])
            ->expectsOutput('Database shop_db could not be created: Access denied to database')
            ->expectsOutputToContain('create the empty database in the hosting panel')->assertExitCode(1);
    }

    /**
     * @description The real server connection: an unreachable server is reported (TCP and unix
     *   socket settings both build a DSN).
     * @input fake mysql on 127.0.0.1:1 (nothing listens); the same with a unix socket path that does not exist.
     * @output exit 1 "Cannot connect to the database server: …" both times.
     */
    public function test_create_database_reports_an_unreachable_server(): void
    {
        config(['database.connections.fake' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'u', 'password' => '']]);
        $this->artisan('db:create-if-missing', ['--connection' => 'fake'])
            ->expectsOutputToContain('Cannot connect to the database server:')->assertExitCode(1);

        config(['database.connections.fake.unix_socket' => '/nonexistent/mysql.sock']);
        $this->artisan('db:create-if-missing', ['--connection' => 'fake'])
            ->expectsOutputToContain('Cannot connect to the database server:')->assertExitCode(1);
    }

    /**
     * @description The first sysadmin: e-mail normalized and validated, name, password typed twice
     *   (hidden) and checked by the password policy; activated account with the sysadmin role, the
     *   e-mail allowed by the access policy, core log without the password.
     * @input role sysadmin; email ' Root@Firma.CZ '; name 'Jan'; passwords: 'short' (policy),
     *   'Valid1!x' + 'other' (mismatch), 'Valid1!x' twice.
     * @output exit 0; user root@firma.cz activated, not blocked, password verifies, role sysadmin;
     *   e-mail rule root@firma.cz; core log sysadmin_created without the password.
     */
    public function test_create_sysadmin(): void
    {
        $this->role('sysadmin');

        $this->artisan('security:create-sysadmin', ['email' => ' Root@Firma.CZ '])
            ->expectsQuestion('Full name', 'Jan')
            ->expectsQuestion('Password (8–64 characters, a letter, a digit and a symbol)', 'short')
            ->expectsQuestion('Password (8–64 characters, a letter, a digit and a symbol)', 'Valid1!x')
            ->expectsQuestion('Password again', 'other')
            ->expectsOutput('The passwords do not match.')
            ->expectsQuestion('Password (8–64 characters, a letter, a digit and a symbol)', 'Valid1!x')
            ->expectsQuestion('Password again', 'Valid1!x')
            ->expectsOutputToContain('Sysadmin root@firma.cz created and activated.')
            ->assertExitCode(0);

        $user = User::where('user_email', 'root@firma.cz')->firstOrFail();
        $this->assertSame('Jan', $user->full_name);
        $this->assertNotNull($user->activated_at);
        $this->assertFalse((bool) $user->is_blocked);
        $this->assertTrue(Hash::check('Valid1!x', $user->user_password_hash));
        $this->assertSame(['sysadmin'], $user->roles()->pluck('role_name')->all());
        $this->assertTrue(CoreEmailAccessRule::where('type', 'email')->where('value', 'root@firma.cz')->exists());
        $this->assertCoreLog('sysadmin_created', 'from the server console: root@firma.cz');
        $this->assertDatabaseMissing('core_logs', ['context_data' => json_encode(['password' => 'Valid1!x'])]);
    }

    /**
     * @description Refusals: no sysadmin role (seed first), invalid / taken e-mail, three invalid
     *   passwords; `--if-none` does nothing once a sysadmin exists; an existing e-mail rule is reused;
     *   an empty name falls back to the default.
     * @input no role; role + 'not-an-email'; existing e-mail; three bad passwords; --if-none with a
     *   sysadmin; asked e-mail + rule existing + empty name.
     * @output exit 1 seed hint; exit 1 validation texts; exit 1 "No valid password entered";
     *   exit 0 "nothing to do"; exit 0 with one rule and name 'System administrator'.
     */
    public function test_create_sysadmin_refusals(): void
    {
        $this->artisan('security:create-sysadmin', ['email' => 'a@b.cz'])
            ->expectsOutputToContain('run `php artisan db:seed --force` first')->assertExitCode(1);

        $this->role('sysadmin');
        $this->artisan('security:create-sysadmin', ['email' => 'not-an-email'])
            ->expectsOutputToContain('must be a valid email address')->assertExitCode(1);
        $this->user(['user_email' => 'taken@b.cz']);
        $this->artisan('security:create-sysadmin', ['email' => 'taken@b.cz'])
            ->expectsOutputToContain('has already been taken')->assertExitCode(1);

        $prompt = 'Password (8–64 characters, a letter, a digit and a symbol)';
        $this->artisan('security:create-sysadmin', ['email' => 'new@b.cz'])
            ->expectsQuestion('Full name', 'X')
            ->expectsQuestion($prompt, 'a')
            ->expectsQuestion($prompt, str_pad('TooLongPassword1!', 65, 'x'))
            ->expectsQuestion($prompt, 'nodigits!')
            ->expectsOutput('No valid password entered - account not created.')
            ->assertExitCode(1);
        $this->assertFalse(User::where('user_email', 'new@b.cz')->exists());

        CoreEmailAccessRule::create(['type' => 'email', 'value' => 'asked@b.cz']);
        $this->artisan('security:create-sysadmin')
            ->expectsQuestion('E-mail of the sysadmin account', 'asked@b.cz')
            ->expectsQuestion('Full name', '')
            ->expectsQuestion($prompt, 'Valid1!x')
            ->expectsQuestion('Password again', 'Valid1!x')
            ->assertExitCode(0);
        $this->assertSame('System administrator', User::where('user_email', 'asked@b.cz')->value('full_name'));
        $this->assertSame(1, CoreEmailAccessRule::where('value', 'asked@b.cz')->count());

        $this->artisan('security:create-sysadmin', ['--if-none' => true])
            ->expectsOutput('A sysadmin account exists already - nothing to do.')->assertExitCode(0);
    }

    /**
     * @description DevelopmentSeeder (local): test sysadmin with the known password, the test
     *   domain allowed, the test roles with permissions chosen from the existing keys by module.
     * @input APP_ENV local; role sysadmin; permissions of core / web / shop / project-portal
     *   (view, create, update, delete, maintenance, tab permissions of their application,
     *   administrators, security).
     * @output user sysadmin@sysadmin.sysadmin (activated, password 123456Ab., role sysadmin);
     *   domain rule sysadmin.sysadmin; read-only-<module> for the core and every application,
     *   full-<application>-core and all-permissions with exactly the expected keys.
     */
    public function test_development_seeder_creates_the_test_data(): void
    {
        Storage::fake('public');
        $this->app['env'] = 'local';
        $this->role('sysadmin');
        $modules = [
            'core' => ['view-core', 'core-view-welcome-page', 'core-administrators-view', 'core-administrators-update', 'core-security-view', 'core-external-links-view', 'core-external-links-create'],
            'web' => ['view-web', 'web-job-applications-view', 'web-job-applications-create', 'web-job-applications-update', 'web-job-applications-delete', 'web-view-dashboard', 'web-set-maintenance-mode'],
            'shop' => ['view-eshop', 'shop-products-view', 'shop-products-update', 'shop-products-delete'],
            'project-portal' => ['view-project-portal', 'project-portal-projects-view', 'project-portal-projects-update'],
        ];
        foreach ($modules as $module => $keys) {
            foreach ($keys as $key) {
                CorePermission::create(['permission_key' => $key, 'module' => $module]);
            }
        }

        $this->seed(DevelopmentSeeder::class);

        $user = User::where('user_email', DevelopmentSeeder::TEST_EMAIL)->firstOrFail();
        $this->assertNotNull($user->activated_at);
        $this->assertTrue(Hash::check('123456Ab.', $user->user_password_hash));
        $this->assertSame(['sysadmin'], $user->roles()->pluck('role_name')->all());
        $this->assertTrue(CoreEmailAccessRule::isEmailAllowed(DevelopmentSeeder::TEST_EMAIL)
            && CoreEmailAccessRule::where('type', 'domain')->where('value', 'sysadmin.sysadmin')->exists());

        $roleKeys = fn (string $name) => CoreRole::where('role_name', $name)->firstOrFail()->permissions()->pluck('permission_key')->sort()->values()->all();
        $sorted = fn (array $keys) => collect($keys)->sort()->values()->all();
        $this->assertSame(['core-administrators-view', 'core-external-links-view', 'core-security-view', 'core-view-welcome-page', 'view-core'], $roleKeys('read-only-core'));
        $this->assertSame(['view-web', 'web-job-applications-view', 'web-view-dashboard'], $roleKeys('read-only-web'));
        $this->assertSame(['shop-products-view', 'view-eshop'], $roleKeys('read-only-shop'));
        $this->assertSame(['project-portal-projects-view', 'view-project-portal'], $roleKeys('read-only-project-portal'));
        foreach (['web', 'shop', 'project-portal'] as $app) {
            $this->assertSame($sorted([...$modules[$app], ...$modules['core']]), $roleKeys("full-{$app}-core"), $app);
        }
        $this->assertSame($sorted(array_merge(...array_values($modules))), $roleKeys('all-permissions'));
        $this->assertStringContainsString('Test role (local development).', CoreRole::where('role_name', 'all-permissions')->value('description'));
        $this->assertSame(3 + 2 * count(AppRegistry::apps()), CoreRole::count());
    }

    /**
     * @description Running it again changes nothing that exists: a changed password and an edited
     *   role stay; nothing is duplicated.
     * @input seeded once; password changed; all-permissions permissions removed; seeded again.
     * @output password unchanged; all-permissions still without permissions; one user, one domain rule, the test roles (2 per application + 2) + sysadmin.
     */
    public function test_development_seeder_never_overwrites(): void
    {
        $this->app['env'] = 'local';
        $this->role('sysadmin');
        CorePermission::create(['permission_key' => 'web-job-applications-view', 'module' => 'web']);
        $this->seed(DevelopmentSeeder::class);

        User::where('user_email', DevelopmentSeeder::TEST_EMAIL)->update(['user_password_hash' => Hash::make('Changed1!')]);
        CoreRole::where('role_name', 'all-permissions')->firstOrFail()->permissions()->sync([]);
        $this->seed(DevelopmentSeeder::class);

        $this->assertTrue(Hash::check('Changed1!', User::where('user_email', DevelopmentSeeder::TEST_EMAIL)->value('user_password_hash')));
        $this->assertSame(0, CoreRole::where('role_name', 'all-permissions')->firstOrFail()->permissions()->count());
        $this->assertSame(1, User::where('user_email', DevelopmentSeeder::TEST_EMAIL)->count());
        $this->assertSame(1, CoreEmailAccessRule::where('value', 'sysadmin.sysadmin')->count());
        $this->assertSame(3 + 2 * count(AppRegistry::apps()), CoreRole::count());
    }

    /**
     * @description Outside APP_ENV=local the seeder refuses (an account with a known password).
     * @input APP_ENV production (testing default replaced); run DevelopmentSeeder.
     * @output RuntimeException; no test account.
     */
    public function test_development_seeder_is_local_only(): void
    {
        $this->app['env'] = 'production';
        try {
            (new DevelopmentSeeder())->run();
            $this->fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('APP_ENV=local', $e->getMessage());
        }
        $this->assertFalse(User::where('user_email', DevelopmentSeeder::TEST_EMAIL)->exists());
    }

    /**
     * @description Base data of every installation: all permission keys, the sysadmin role with
     *   all of them, the page titles, document types and the web / e-shop settings rows.
     * @input empty database (test schema); BaseDataSeeder.
     * @output permissions = the data files of the core and of every registered application (keys incl.
     *   view-core, view-web, view-eshop, view-project-portal, core-administrators-view);
     *   sysadmin with every permission and protected; 33 titles (6 of the reservations) incl. web.not-found and shop.cookies-policy, none of the
     *   administration (its tab title is a text of the admin UI); types gdpr / tos / cookies; web + shop active; placeholder company details
     *   (English, example.com, no analytics ID - the GA field switched off) with the default logo;
     *   neutral page titles ("Company name", no brand); English legal templates
     *   8 / 10 / 7 sections with placeholders; logo + flags on the public disk; the e-shop row
     *   with the Czech order e-mail texts; the 8 payment methods (only cash active, fees 0, no
     *   bank details, default icons on the public disk) and the active store pickup; no account.
     */
    public function test_base_data_seeder(): void
    {
        Storage::fake('public');
        $this->seed(BaseDataSeeder::class);

        $company = SiteSetting::firstOrFail();
        $this->assertSame('Company name Ltd.', $company->company_name);
        $this->assertSame('info@example.com', $company->contact_email);
        $this->assertNull($company->google_analytics_id);
        $this->assertSame(['google_analytics_id', 'register_entry'], $company->hidden_fields);
        $homeTitle = json_decode((string) DB::table('legal_page_titles')->where('area', 'web')->where('page_key', 'home')->value('title_i18n'), true);
        $this->assertSame('Home | Company name', $homeTitle['en']);
        $this->assertSame(0, DB::table('legal_page_titles')->where('title_i18n', 'like', '%JonclSolutions%')->count());
        $this->assertSame(BaseDataSeeder::DEFAULT_LOGO_PATH, $company->logo_path);
        $this->assertSame('Your company tagline', $company->brand_tagline_i18n['en']);
        $counts = [];
        foreach (['gdpr', 'tos', 'cookies'] as $slug) {
            $sections = DocumentSection::where('document_type_id', DocumentType::where('slug', $slug)->value('id'))->orderBy('position')->get();
            $counts[$slug] = $sections->count();
            $this->assertSame(['en'], $sections->pluck('lang')->unique()->values()->all());
            $this->assertSame(range(1, $sections->count()), $sections->pluck('position')->all());
        }
        $this->assertSame(['gdpr' => 8, 'tos' => 10, 'cookies' => 6], $counts);
        // the accessibility statement also in Czech, both languages with the same sections
        $statement = DocumentSection::where('document_type_id', DocumentType::where('slug', 'accessibility')->value('id'))->get()->groupBy('lang');
        $this->assertSame([range(1, 8), range(1, 8)], [$statement['cz']->sortBy('position')->pluck('position')->all(), $statement['en']->sortBy('position')->pluck('position')->all()]);
        // the templates are drafts with placeholders and headings without a number, nothing published
        $this->assertStringContainsString('[Company name]', DocumentSection::where('heading', 'Controller of personal data')->value('content'));
        $this->assertSame(0, DocumentVersion::count());
        Storage::disk('public')->assertExists([BaseDataSeeder::DEFAULT_LOGO_PATH, BaseDataSeeder::DEFAULT_FLAG_PATH]);

        $expected = array_column(BaseDataSeeder::permissions(), 'permission_key');
        $this->assertContains('view-project-portal', $expected);
        $this->assertEqualsCanonicalizing($expected, CorePermission::pluck('permission_key')->all());
        $sysadmin = CoreRole::where('role_name', 'sysadmin')->firstOrFail();
        $this->assertTrue($sysadmin->isProtected());
        $this->assertSame(count($expected), $sysadmin->permissions()->count());
        $this->assertSame(46, DB::table('legal_page_titles')->count());
        $this->assertTrue(DB::table('legal_page_titles')->where(['area' => 'web', 'page_key' => 'not-found'])->exists());
        $this->assertSame('/projects/login/:token', DB::table('legal_page_titles')->where(['area' => 'project-portal', 'page_key' => 'login'])->value('route_path'));
        $this->assertSame('/booking/cancel/:token', DB::table('legal_page_titles')->where(['area' => 'booking', 'page_key' => 'cancel'])->value('route_path'));
        $this->assertFalse(DB::table('legal_page_titles')->where('area', 'admin')->exists());
        $this->assertEqualsCanonicalizing(['gdpr', 'tos', 'cookies', 'accessibility'], DocumentType::pluck('slug')->all());
        $this->assertTrue(WebSiteSetting::firstOrFail()->is_web_active);
        $this->assertSame('Your request has been accepted', WebSiteSetting::firstOrFail()->raw_request_email_title_i18n['en']);
        $this->assertTrue(ShopSiteSetting::firstOrFail()->is_shop_active);
        $this->assertSame(['cz' => 'Potvrzení objednávky', 'en' => 'Order confirmation'], ShopSiteSetting::firstOrFail()->order_email_subject_i18n);
        $this->assertSame('Celkem k úhradě vč. DPH', ShopSiteSetting::firstOrFail()->order_email_labels_i18n['cz']['label_total']);

        $payments = ShopPaymentMethod::orderBy('sort_order')->get();
        $this->assertSame(['bank_transfer_cz', 'bank_transfer_sepa', 'stripe_card', 'apple_pay', 'google_pay', 'paypal', 'cash_on_delivery', 'cash'], $payments->pluck('code')->all());
        $this->assertSame(['cash'], $payments->where('is_active', true)->pluck('code')->values()->all());
        $this->assertSame(0.0, (float) $payments->sum('price'));
        $this->assertSame([null], $payments->pluck('bank_iban')->unique()->values()->all());
        $this->assertSame('payment-methods-images/default-cash.svg', $payments->last()->image_path);
        Storage::disk('public')->assertExists(array_values(array_unique($payments->pluck('image_path')->all())));
        $shipping = ShopShippingMethod::sole();
        $this->assertSame(['local_pickup', 'Osobní odběr na prodejně', 'store', 0.0, true], [$shipping->code, $shipping->name, $shipping->shipping_type, (float) $shipping->base_price, (bool) $shipping->is_active]);
        $this->assertSame(0, User::count());
    }

    /**
     * @description The e-shop methods are added by code only: edited ones stay, a deleted shipping
     *   method is not created again, a missing payment method is added; a former logo on the
     *   public disk is used instead of the default icon.
     * @input Former logo payment-methods-images/paypal.png on the disk; seeded; cash renamed and
     *   switched off, store pickup deleted, apple_pay row removed; seeded again.
     * @output paypal with its former logo; cash edited; no active shipping method (the deleted
     *   one stays deleted); apple_pay back; still 8 payment methods.
     */
    public function test_base_data_seeder_shop_methods_only_add(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('payment-methods-images/paypal.png', 'logo');
        $this->seed(BaseDataSeeder::class);
        $this->assertSame('payment-methods-images/paypal.png', ShopPaymentMethod::where('code', 'paypal')->value('image_path'));

        ShopPaymentMethod::where('code', 'cash')->update(['name' => 'Hotově', 'is_active' => false]);
        ShopShippingMethod::where('code', 'local_pickup')->firstOrFail()->delete();
        ShopPaymentMethod::where('code', 'apple_pay')->forceDelete();

        $this->seed(BaseDataSeeder::class);

        $this->assertSame(['Hotově', false], [ShopPaymentMethod::where('code', 'cash')->value('name'), (bool) ShopPaymentMethod::where('code', 'cash')->value('is_active')]);
        $this->assertSame(0, ShopShippingMethod::count());
        $this->assertSame(1, ShopShippingMethod::withTrashed()->count());
        $this->assertTrue(ShopPaymentMethod::where('code', 'apple_pay')->exists());
        $this->assertSame(8, ShopPaymentMethod::count());
    }

    /**
     * @description VT-17: the core is seeded without any module - a module seeder that is not
     *   registered or whose class no longer exists (module folder removed) is skipped, the
     *   sysadmin role gets the core permissions only.
     * @input config apps.apps = [missing manifest, a non-manifest class]; BaseDataSeeder; then
     *   only the web application registered.
     * @output modules() []; 30 core permissions incl. view-core, no web-/shop- key; sysadmin 30;
     *   no page title (the administration has none); no web / shop settings rows; logo and the flag
     *   of Czech (central languages); company details + legal types; then web only: 45 permissions incl. view-web (no project-portal-* - they
     *   belong to the project portal), web settings row, no shop row.
     */
    public function test_base_data_seeder_without_modules(): void
    {
        Storage::fake('public');
        config(['apps.apps' => ['App\\Services\\Removed\\RemovedApp', \stdClass::class]]);
        $this->assertSame([], BaseDataSeeder::modules());

        $this->seed(BaseDataSeeder::class);

        $keys = CorePermission::pluck('permission_key')->all();
        $this->assertCount(30, $keys);
        $this->assertContains('view-core', $keys);
        $this->assertSame([], array_values(array_filter($keys, fn ($k) => preg_match('/^(web|shop)-|^view-(web|eshop)$/', $k))));
        $this->assertSame(30, CoreRole::where('role_name', 'sysadmin')->firstOrFail()->permissions()->count());
        $this->assertSame(0, DB::table('legal_page_titles')->count());
        $this->assertSame(0, WebSiteSetting::count());
        $this->assertSame(0, ShopSiteSetting::count());
        $this->assertSame(0, ShopPaymentMethod::count());
        // the flag of Czech belongs to the central languages - also without any application
        Storage::disk('public')->assertExists([BaseDataSeeder::DEFAULT_LOGO_PATH, BaseDataSeeder::DEFAULT_FLAG_PATH]);
        $this->assertTrue(SiteSetting::query()->exists());
        $this->assertEqualsCanonicalizing(['gdpr', 'tos', 'cookies', 'accessibility'], DocumentType::pluck('slug')->all());

        config(['apps.apps' => [\App\Apps\Web\WebApp::class]]);
        $this->seed(BaseDataSeeder::class);

        $this->assertSame(45, CorePermission::count());
        $this->assertSame(45, CoreRole::where('role_name', 'sysadmin')->firstOrFail()->permissions()->count());
        $this->assertTrue(CorePermission::where('permission_key', 'view-web')->exists());
        $this->assertSame(1, WebSiteSetting::count());
        $this->assertSame(0, ProjectPortalSetting::count());
        $this->assertSame(0, ShopSiteSetting::count());
    }

    /**
     * @description Running it again only adds: edited texts / settings stay, a deleted sysadmin role
     *   is restored, a new permission key goes to the sysadmin role, nothing is duplicated.
     * @input seeded; title + permission description + shop setting + company name edited; gdpr
     *   sections replaced by an own Czech one; logo file replaced, one flag deleted; sysadmin
     *   soft-deleted; one permission row removed; seeded again.
     * @output edits kept (company, own gdpr section only, own logo); deleted flag restored; role
     *   restored with every permission of the data files; no duplicate; 33 titles, 1 row in each
     *   settings table.
     */
    public function test_base_data_seeder_only_adds(): void
    {
        Storage::fake('public');
        $this->seed(BaseDataSeeder::class);
        SiteSetting::firstOrFail()->update(['company_name' => 'My company']);
        $gdprId = DocumentType::where('slug', 'gdpr')->value('id');
        DocumentSection::where('document_type_id', $gdprId)->delete();
        DocumentSection::create(['document_type_id' => $gdprId, 'position' => 1, 'heading' => 'Mine', 'content' => 'My text', 'lang' => 'cz']);
        Storage::disk('public')->put(BaseDataSeeder::DEFAULT_LOGO_PATH, 'my logo');
        Storage::disk('public')->delete(BaseDataSeeder::DEFAULT_FLAG_PATH);
        DB::table('legal_page_titles')->where(['area' => 'web', 'page_key' => 'home'])->update(['title_i18n' => '{"cz":"Můj titulek"}']);
        CorePermission::where('permission_key', 'view-core')->update(['description' => 'edited']);
        ShopSiteSetting::firstOrFail()->update(['is_shop_active' => false]);
        CoreRole::where('role_name', 'sysadmin')->firstOrFail()->delete();
        CorePermission::where('permission_key', 'web-job-applications-delete')->delete();

        $this->seed(BaseDataSeeder::class);

        $this->assertSame('{"cz":"Můj titulek"}', DB::table('legal_page_titles')->where(['area' => 'web', 'page_key' => 'home'])->value('title_i18n'));
        $this->assertSame('edited', CorePermission::where('permission_key', 'view-core')->value('description'));
        $this->assertFalse(ShopSiteSetting::firstOrFail()->is_shop_active);
        $role = CoreRole::where('role_name', 'sysadmin')->firstOrFail();
        $this->assertSame(count(BaseDataSeeder::permissions()), $role->permissions()->count());
        $this->assertSame(count(BaseDataSeeder::permissions()), CorePermission::count());
        $this->assertSame(46, DB::table('legal_page_titles')->count());
        $this->assertSame(1, WebSiteSetting::count());
        $this->assertSame(1, ProjectPortalSetting::count());
        $this->assertSame(1, BookingSetting::count());
        $this->assertSame(1, ShopSiteSetting::count());
        $this->assertSame('My company', SiteSetting::firstOrFail()->company_name);
        $this->assertSame(1, SiteSetting::count());
        $this->assertSame(['Mine'], DocumentSection::where('document_type_id', $gdprId)->pluck('heading')->all());
        $this->assertSame('my logo', Storage::disk('public')->get(BaseDataSeeder::DEFAULT_LOGO_PATH));
        Storage::disk('public')->assertExists(BaseDataSeeder::DEFAULT_FLAG_PATH);
    }

    /**
     * @description db:seed: base data always, the test account and roles only with APP_ENV=local.
     * @input DatabaseSeeder with APP_ENV production; then with APP_ENV local.
     * @output production: sysadmin role, no account, no test role; local: test account + the test roles (2 per application + 2).
     */
    public function test_database_seeder_adds_development_data_only_locally(): void
    {
        Storage::fake('public');
        $this->app['env'] = 'production';
        // --force: db:seed asks for a confirmation in production (as on the server).
        $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])->assertExitCode(0);
        $this->assertTrue(CoreRole::where('role_name', 'sysadmin')->exists());
        $this->assertSame(0, User::count());
        $this->assertSame(1, CoreRole::count());

        $this->app['env'] = 'local';
        $this->seed(DatabaseSeeder::class);
        $this->assertTrue(User::where('user_email', DevelopmentSeeder::TEST_EMAIL)->exists());
        $this->assertSame(3 + 2 * count(AppRegistry::apps()), CoreRole::count());
    }
}
