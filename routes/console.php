<?php

use App\Enums\MoneyAccountKind;
use App\Exceptions\BusinessRuleException;
use App\Models\Account;
use App\Models\CustodyReminder;
use App\Models\Debt;
use App\Models\FinancialTransaction;
use App\Models\LedgerEntry;
use App\Models\MoneyAccount;
use App\Models\PaymentAllocation;
use App\Models\SyncRun;
use App\Models\User;
use App\Models\WhatsappOutbox;
use App\Platform\ClientBackups;
use App\Platform\Php;
use App\Platform\PlatformAdmin;
use App\Platform\PlatformAudit;
use App\Platform\PlatformInstaller;
use App\Platform\SubscriptionAlerts;
use App\Platform\Tenant;
use App\Platform\TenantManager;
use App\Platform\TenantStats;
use App\Services\Audit;
use App\Services\BackupService;
use App\Services\Ledger;
use App\Services\PaymentService;
use App\Services\Settings;
use App\Services\TreasuryService;
use App\Sync\CompanySync;
use App\Sync\FtthApiClient;
use App\WhatsApp\CustodyReminders;
use App\WhatsApp\Gateway;
use App\WhatsApp\Inbox;
use App\WhatsApp\LineWatch;
use App\WhatsApp\Notifier;
use App\WhatsApp\Outbox;
use App\WhatsApp\WahaGateway;
use Carbon\CarbonImmutable;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

// Debts that old advance credit paid on its own (a `credit_application` with no reversal): lists them
// from a date; with --apply each is owed again and the credit becomes a cash activation (audited).
Artisan::command('credits:undo {--since= : Only applications from this date (Y-m-d)} {--apply : Owe the debts again}', function (PaymentService $payments) {
    $query = FinancialTransaction::where('txn_type', 'credit_application')->where('source_type', (new Debt)->getMorphClass())
        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('financial_transactions as r')->whereColumn('r.reverses_txn_id', 'financial_transactions.id'));
    if ($this->option('since')) {
        $query->where('occurred_at', '>=', CarbonImmutable::parse($this->option('since'), config('app.timezone'))->startOfDay());
    }
    $debts = Debt::with('subscriber:id,full_name')->whereIn('id', $query->pluck('source_id')->unique())->orderBy('id')->get();
    if ($debts->isEmpty()) {
        $this->info('No debt was paid from advance credit.');

        return 0;
    }
    $total = 0;
    foreach ($debts as $debt) {
        $amount = (int) PaymentAllocation::whereIn('txn_id', $payments->creditApplications($debt)->pluck('id'))->where('is_reversed', false)->sum('amount');
        $note = '';
        if ($this->option('apply')) {
            try {
                $amount = app(Audit::class)->withSource('system', fn () => $payments->undoCreditApplications($debt, 'credits:undo'));
            } catch (BusinessRuleException $e) {
                $note = ' (skipped: '.$e->getMessage().')';
                $amount = 0;
            }
        }
        $total += $amount;
        $this->line(sprintf('%s · %s: %s %s%s', $debt->subscriber?->full_name, $debt->number, $this->option('apply') ? 'owed again' : 'paid from credit', number_format($amount), $note));
    }
    $this->info(($this->option('apply') ? 'Owed again: ' : 'Paid from credit (run with --apply to owe them again): ').number_format($total).' IQD on '.$debts->count().' debts.');

    return 0;
})->purpose('List (or undo with --apply) debts that old advance credit paid');

// How many accounts hold advance credit («رصيد مقدم») and how much: a reading only, nothing changes.
Artisan::command('credits:list {--all : Print every account, not only the first 50}', function (Ledger $ledger) {
    $rows = LedgerEntry::where('ledger_account_id', $ledger->accountId(Ledger::CUSTOMER_CREDIT))
        ->whereNotNull('account_id')->groupBy('account_id')
        ->selectRaw('account_id, sum(credit - debit) as credit')->havingRaw('sum(credit - debit) > 0')
        ->orderByDesc('credit')->get();
    if ($rows->isEmpty()) {
        $this->info('No account has advance credit.');

        return 0;
    }
    $accounts = Account::with('subscriber:id,full_name')->whereIn('id', $rows->pluck('account_id'))->get()->keyBy('id');
    foreach ($this->option('all') ? $rows : $rows->take(50) as $row) {
        $account = $accounts->get($row->account_id);
        $debt = (int) Debt::where('account_id', $row->account_id)->whereIn('status', ['open', 'partial'])->sum('balance');
        $this->line(sprintf('%s (%s): credit %s%s', $account?->subscriber?->full_name ?? '?', $account?->username ?? $row->account_id, number_format((int) $row->credit), $debt > 0 ? ', unpaid debts '.number_format($debt) : ''));
    }
    if (! $this->option('all') && $rows->count() > 50) {
        $this->line('… and '.($rows->count() - 50).' more (run with --all).');
    }
    $this->info('Accounts with advance credit: '.$rows->count().' · total '.number_format((int) $rows->sum('credit')).' IQD.');

    return 0;
})->purpose('Count and list the accounts that hold advance credit (read only)');

// Removes the old advance credit from the accounts: each becomes a cash activation (one ledger
// posting per account). Lists what it would do; --apply does it. Boxes, custody and debts do not change.
Artisan::command('credits:clear {--apply : Clear the credit}', function (PaymentService $payments) {
    $credits = $payments->creditAccounts();
    if ($credits->isEmpty()) {
        $this->info('No account has advance credit.');

        return 0;
    }
    if (! $this->option('apply')) {
        $this->info('Would clear '.number_format($credits->sum()).' IQD of advance credit on '.$credits->count().' accounts (run with --apply). Boxes and debts do not change.');

        return 0;
    }
    $cleared = 0;
    app(Audit::class)->withSource('system', function () use ($credits, $payments, &$cleared) {
        foreach (Account::whereIn('id', $credits->keys())->get() as $account) {
            $cleared += $payments->clearCredit($account, 'حذف الأرصدة المقدمة القديمة');
        }
    });
    $this->info('Cleared '.number_format($cleared).' IQD of advance credit on '.$credits->count().' accounts. Left: '.number_format($payments->creditAccounts()->sum()).' IQD.');

    return 0;
})->purpose('Turn the old advance credit into cash activations (list, or do it with --apply)');

// Sets up the platform (SaaS) database and registers this system as client 1; safe on every start.
Artisan::command('platform:install', function (PlatformInstaller $installer) {
    $result = $installer->install();
    $this->info(($result['created_database'] ? 'Platform database created. ' : '')."Client 1: {$result['tenant']->name} ({$result['tenant']->database}).");
})->purpose('Set up the platform database and register the original system as client 1');

// Runs a command once per client, each in its own process on its own database (TENANT=slug), side
// by side so one client's pauses never hold up another. Before the platform exists: just client 1.
Artisan::command('tenants:each {task : The command and its options, quoted} {--timeout=0 : Seconds before a client\'s run is stopped (0 = no limit)}', function (TenantManager $tenants) {
    $timeout = max(0, (int) $this->option('timeout'));
    $task = preg_split('/\s+/', trim($this->argument('task')));
    // Before the platform database exists there is only client 1: one run, no TENANT.
    $slugs = $tenants->runnableSlugs() ?? [null];
    $pool = Process::pool(function (Pool $pool) use ($slugs, $task) {
        foreach ($slugs as $slug) {
            $pool->as($slug ?? 'main')->path(base_path())->env($slug === null ? [] : ['TENANT' => $slug])->forever()
                ->command([Php::binary(), 'artisan', ...$task, '--no-interaction']);
        }
    })->start();
    // A client's run that hangs past the limit is stopped on its own (the others carry on), so it
    // never holds the next scheduled runs back for ever.
    if ($timeout > 0) {
        $deadline = microtime(true) + $timeout;
        while ($pool->running()->isNotEmpty() && microtime(true) < $deadline) {
            usleep(200_000);
        }
        foreach ($pool as $slug => $process) {
            if ($process->running()) {
                $process->stop(5);
                $this->error("[{$slug}] stopped after {$timeout}s");
            }
        }
    }
    $results = $pool->wait();
    $failed = 0;
    foreach ($results as $slug => $result) {
        $output = trim($result->output()."\n".$result->errorOutput());
        if ($output !== '') {
            $this->line("[{$slug}] ".$output);
        }
        $failed += $result->failed() ? 1 : 0;
    }

    return $failed === 0 ? 0 : 1;
})->purpose('Run a command for every client, each on its own database');

// Builds a NEW client's database (run by TenantProvisioner with TENANT=slug): its tables, the starting
// reference data and its manager account. Refuses client 1 and any database that already has users.
Artisan::command('platform:provision', function (TenantManager $tenants) {
    $tenant = $tenants->current();
    if ($tenant === null || $tenants->isHome()) {
        $this->error('Refused: platform:provision only builds a new client (TENANT=slug), never client 1.');

        return 1;
    }
    if (Schema::hasTable('users') && DB::table('users')->exists()) {
        $this->error("Refused: {$tenant->database} already has users.");

        return 1;
    }
    $this->call('migrate', ['--force' => true]);
    $this->callSilently('db:seed', ['--force' => true]);

    // The seeded first admin becomes the client's manager, with the owner's chosen details.
    $username = (string) getenv('PROVISION_USERNAME');
    $password = (string) getenv('PROVISION_PASSWORD');
    if ($username === '' || strlen($password) < 8) {
        $this->error('Missing manager username or password.');

        return 1;
    }
    $admin = User::role('admin')->orderBy('id')->firstOrFail();
    $admin->forceFill([
        'name' => (string) getenv('PROVISION_NAME') ?: 'المدير',
        'username' => $username,
        'password' => $password,
        'phone' => ((string) getenv('PROVISION_PHONE')) ?: null,
        'password_changed_at' => null,
    ])->save();
    app(Settings::class)->set('company.name', (string) getenv('PROVISION_COMPANY'));
    $this->info("Client {$tenant->slug} ready on {$tenant->database}.");
})->purpose('Build a new client database (internal)');

// The platform owner's account, from the server's command line only (the password is typed, hidden).
Artisan::command('platform:admin {username} {--name= : Display name}', function (string $username) {
    $password = (string) $this->secret('كلمة المرور (12 حرفاً على الأقل)');
    if (strlen($password) < 12 || $password !== (string) $this->secret('أعد كتابة كلمة المرور')) {
        $this->error('Passwords do not match or are shorter than 12 characters.');

        return 1;
    }
    $admin = PlatformAdmin::whereRaw('lower(username) = ?', [strtolower($username)])->first() ?? new PlatformAdmin(['username' => $username]);
    $admin->fill(['name' => $this->option('name') ?: ($admin->name ?: $username), 'password' => $password, 'is_active' => true])->save();
    app(PlatformAudit::class)->log($admin->wasRecentlyCreated ? 'platform_admin.created' : 'platform_admin.password_reset', null, null, ['username' => $admin->username]);
    $this->info("Platform owner «{$admin->username}» saved.");
})->purpose('Create the platform owner account or reset its password');

// The subscribers and staff counts shown on the platform panel.
Artisan::command('platform:stats', function (TenantStats $stats) {
    $this->info('Clients refreshed: '.$stats->refreshAll());
})->purpose('Refresh the per-client counts on the platform panel');
Schedule::command('platform:stats')->hourly()->withoutOverlapping(30);

// «تنبيه قرب انتهاء الاشتراك» (7, 3, 1 days and the day itself), each raised once.
Artisan::command('platform:alerts', function (SubscriptionAlerts $alerts) {
    $this->info('Alerts raised: '.$alerts->scan());
})->purpose('Raise the subscription alerts that are due');
Schedule::command('platform:alerts')->hourly()->withoutOverlapping(30);

// The daily copy of the platform database and of every client's database but client 1's.
Artisan::command('platform:backup', function (ClientBackups $backups) {
    $failed = 0;
    foreach ($backups->run() as $database => $result) {
        $ok = ! str_starts_with($result, 'failed:');
        $failed += $ok ? 0 : 1;
        $ok ? $this->info("{$database}: {$result}") : $this->error("{$database}: {$result}");
    }

    return $failed === 0 ? 0 : 1;
})->purpose('Back up the platform database and the clients\' databases');
Schedule::command('platform:backup')->dailyAt('03:30')->timezone('Asia/Baghdad')->withoutOverlapping(120);

// A client's own WhatsApp (QR) service, for deploy/client-whatsapp.sh: makes its keys once (kept
// encrypted in the platform database) and prints them as the service's environment lines.
Artisan::command('platform:whatsapp {slug} {--url= : The service inside the server, e.g. http://waha-slug:3000}', function (string $slug) {
    $tenant = Tenant::where('slug', $slug)->first();
    if ($tenant === null || $tenant->database === app(TenantManager::class)->homeDatabase()) {
        $this->error("No such client (client 1 keeps the server's own WhatsApp): {$slug}");

        return 1;
    }
    $url = (string) ($this->option('url') ?: "http://waha-{$slug}:3000");
    if (! preg_match('#^http://waha-[a-z0-9-]+:3000$#', $url)) {
        $this->error("Unexpected service address: {$url}");

        return 1;
    }
    $new = ! $tenant->hasWhatsapp();
    $tenant->forceFill([
        'waha_url' => $url,
        'waha_api_key' => $tenant->waha_api_key ?: bin2hex(random_bytes(32)),
        'waha_webhook_secret' => $tenant->waha_webhook_secret ?: bin2hex(random_bytes(32)),
    ])->save();
    if ($new) {
        app(PlatformAudit::class)->log('tenant.whatsapp_service', $tenant, null, ['waha_url' => $url]);
    }
    $this->line('WAHA_API_KEY='.$tenant->waha_api_key);
})->purpose('Create (once) and print the keys of a client\'s own WhatsApp service');

// Which client this process works on (for checks and for `tenants:each`).
Artisan::command('tenants:current', function (TenantManager $tenants) {
    $this->line(($tenants->current()?->slug ?? 'main').' '.config('database.connections.'.config('database.default').'.database'));
})->purpose('Show the client and database this process works on');

Artisan::command('backup:run', function (BackupService $backups) {
    $run = $backups->run('cli');
    $run->status === 'success'
        ? $this->info("Backup uploaded: {$run->file_name}")
        : $this->error("Backup failed: {$run->error}");

    return $run->status === 'success' ? 0 : 1;
})->purpose('Dump the database and upload it to Google Drive');

// On servers that run the scheduler (the Docker Compose setup). Free hosts use the GitHub Actions trigger instead.
Schedule::command('tenants:each', ['backup:run'])->dailyAt('03:00')->timezone('Asia/Baghdad')->withoutOverlapping();

Artisan::command('company:sync {--scheduled : Run only when automatic sync is on and its interval has passed}', function (CompanySync $sync, Settings $settings) {
    if ($this->option('scheduled')) {
        $last = SyncRun::whereIn('trigger', ['schedule', 'cli'])->latest('started_at')->value('started_at');
        $due = $last === null || CarbonImmutable::parse($last)->addMinutes(max(15, (int) $settings->get('sync.interval_minutes')))->subMinute()->isPast();
        if (! $settings->get('sync.enabled') || ! $due) {
            return 0;
        }
    }
    $run = $sync->run($this->option('scheduled') ? 'schedule' : 'cli');
    $run->status === 'success'
        ? $this->info('Synced: '.json_encode(array_diff_key($run->stats, ['errors' => 1])))
        : $this->error("Sync failed: {$run->error}");

    return $run->status === 'success' ? 0 : 1;
})->purpose('Update subscribers from the company site and detect renewals');

Schedule::command('tenants:each', ['company:sync --scheduled'])->everyFiveMinutes()->withoutOverlapping(30);

Artisan::command('company:keep-session', function (FtthApiClient $client) {
    try {
        $client->keepAlive() ? $this->info('Company session renewed.') : $this->line('No refresh token stored.');
    } catch (Throwable $e) {
        $this->error($e->getMessage());

        return 1;
    }

    return 0;
})->purpose('Renew the company sign-in with the stored refresh token so it never expires from idleness');

// EarthLink ends idle sign-ins after a while; renewing every 10 minutes keeps the refresh token valid.
Schedule::command('tenants:each', ['company:keep-session'])->everyTenMinutes()->withoutOverlapping(5);

Artisan::command('whatsapp:scan', function (Notifier $notifier, Inbox $inbox) {
    $inbox->closeStuck();
    $alerts = $notifier->scanSecondaryExpiring();
    $messages = $notifier->scanSubscribers();
    $this->info("Queued {$alerts} staff alerts and {$messages} subscriber messages.");
})->purpose('Queue the WhatsApp alerts for staff and the automatic messages for subscribers');

Artisan::command('whatsapp:dispatch {--line=all : main = the commands phone only, notify = the subscribers phone only}', function (Outbox $outbox, Gateway $gateway, Settings $settings, Notifier $notifier) {
    // Never wait for ever on a row another process holds, nor on a stuck query.
    if (DB::getDriverName() === 'pgsql') {
        DB::statement("set lock_timeout = '20s'");
        DB::statement("set statement_timeout = '60s'");
    }
    $only = in_array($this->option('line'), ['main', 'notify'], true) ? $this->option('line') : 'all';
    $separate = $outbox->separateLines();
    // Each phone has its own run (--line), so one phone that is slow, cut off or banned never holds the
    // other back; with one phone, the «main» run sends everything.
    if ($only !== 'notify') {
        // Note reminders are queued here, every minute, so they go out at the time chosen.
        $notifier->noteReminders();
        $notifier->activationReminders();
        // With the QR connection, nothing is tried while the phone is not linked: the queue waits.
        if ($settings->get('whatsapp.driver') === 'meta' || ($gateway instanceof WahaGateway && $gateway->isConnected())) {
            [$sent, $failed] = $outbox->dispatch($gateway, line: $separate ? 'main' : 'all');
            if ($sent + $failed > 0) {
                $this->info("Sent {$sent}, failed {$failed}.");
            }
        }
    }
    // The subscribers' messages wait for the second phone; they never go out from the staff's number.
    if ($only !== 'main' && $separate && ($notify = WahaGateway::line('notify'))->isConnected()) {
        [$sent, $failed] = $outbox->dispatch($notify, line: 'notify');
        if ($sent + $failed > 0) {
            $this->info("Notifications line: sent {$sent}, failed {$failed}.");
        }
    }

    return 0;
})->purpose('Send queued WhatsApp messages slowly from the linked phone');

// Note, activation and «قرضه» reminders are queued on their own every minute, so a long sending run
// (pauses between messages) never holds them back; the dispatch below still queues them too (each is
// queued once: sent_at and the outbox reference keep it so).
Artisan::command('whatsapp:reminders', function (Notifier $notifier) {
    $queued = $notifier->noteReminders() + $notifier->activationReminders() + app(CustodyReminders::class)->queueDue();
    if ($queued > 0) {
        $this->info("Queued {$queued} reminders.");
    }

    return 0;
})->purpose('Queue the WhatsApp reminders that are due now');

// Read only: why «تذكير تنزيل العهدة» did or did not go out today.
Artisan::command('custody:check', function (Settings $settings, TreasuryService $treasury) {
    if (! Schema::hasTable('custody_reminders')) {
        $this->error('التحديث مالت تذكير العهدة ما وصل للسيرفر بعد: شغّل bash ~/subs/deploy/update.sh');

        return 1;
    }
    $now = CarbonImmutable::now(config('app.timezone'));
    $this->line('الوقت هسه (بغداد): '.$now->format('Y/m/d H:i'));
    $this->line('التذكير مشغّل: '.($settings->get('alerts.custody') ? 'نعم' : 'لا ← شغّله من إعدادات الواتساب'));
    $hour = (int) $settings->get('alerts.custody_hour');
    $this->line("الساعة: {$hour}".((int) $now->format('G') < $hour ? ' ← بعد ما وصل وقته اليوم' : ''));
    $this->line('لوحة تحكم الواتساب (حتى ينقرا ردّك «نعم»): '.($settings->get('whatsapp.enabled') ? 'مشغّلة' : 'متوقفة ← شغّلها من إعدادات الواتساب'));
    $box = CustodyReminders::box();
    $this->line('صندوق الاستلام: '.($box?->name ?? 'ما اكو صندوق نقدي مفعّل ← ما يوصل شي'));
    $numbers = CustodyReminders::adminNumbers();
    $this->line('أرقام المدير: '.($numbers->isEmpty() ? 'ولا رقم ← أضف رقم المدير بـ«الأرقام المصرح لها» واربطه بحساب المدير' : $numbers->map(fn ($n) => $n->phone.' ('.$n->user->name.')')->implode('، ')));
    $custodies = MoneyAccount::with('user')->where('kind', MoneyAccountKind::Custody)->whereNotNull('user_id')->get();
    $this->line('العهد:');
    foreach ($custodies as $c) {
        $this->line('  '.$c->user?->name.': '.number_format($treasury->balance($c))
            .' · الباقي من قبل اليوم: '.number_format(app(CustodyReminders::class)->leftover($c, $now->startOfDay()))
            .($c->user?->is_active ? '' : ' (الموظف غير فعّال)'));
    }
    if ($custodies->isEmpty()) {
        $this->line('  ما اكو أي عهدة');
    }
    $this->line('تذكيرات اليوم:');
    foreach (CustodyReminder::with('user')->whereDate('reminded_on', $now->toDateString())->get() as $r) {
        $out = WhatsappOutbox::where('reference', "custody:{$r->id}")->first();
        $this->line("  {$r->user->name}: {$r->status} · الرسالة: ".($out ? $out->status.($out->error ? ' ('.mb_substr($out->error, 0, 120).')' : '') : 'ما انضافت'));
    }

    return 0;
})->purpose('Show why the custody handover reminder did or did not go out (read only)');

// Read only: why WhatsApp messages are or are not going out right now.
Artisan::command('whatsapp:check', function (Outbox $outbox, Gateway $gateway, Settings $settings) {
    $now = CarbonImmutable::now(config('app.timezone'));
    $this->line('الوقت هسه (بغداد): '.$now->format('Y/m/d H:i'));
    $this->line('طريقة الربط: '.$settings->get('whatsapp.driver'));
    $lines = ['main' => $gateway];
    if ($outbox->separateLines()) {
        $lines['notify'] = WahaGateway::line('notify');
    }
    foreach ($lines as $name => $line) {
        $state = $line instanceof WahaGateway ? $line->status()['status'] : 'meta';
        $this->line("الهاتف {$name}: {$state}".($state === 'WORKING' || $state === 'meta' ? '' : ' ← مو متصل، الرسائل تنتظر'));
    }
    $this->line('رسائل المشتركين بالنهار من '.$settings->get('whatsapp.send_from_hour').' إلى '.$settings->get('whatsapp.send_until_hour')
        .($outbox->duringDay(CarbonImmutable::now()) ? ' (هسه نهار)' : ' (هسه ليل: تنبيهات الموظفين بس)'));
    $sentToday = WhatsappOutbox::where('status', 'sent')->where('sent_at', '>=', $now->startOfDay())->where('kind', 'not like', 'alert\\_%')->count();
    $this->line('حد اليوم للمشتركين: '.$sentToday.' من '.$settings->get('whatsapp.daily_limit'));
    $last = WhatsappOutbox::where('status', 'sent')->max('sent_at');
    $this->line('آخر رسالة انرسلت: '.($last ? CarbonImmutable::parse($last)->setTimezone(config('app.timezone'))->format('Y/m/d H:i') : 'ولا وحدة'));
    $this->line('بالانتظار:');
    foreach (WhatsappOutbox::where('status', 'pending')->selectRaw('kind, count(*) as c, min(created_at) as oldest')->groupBy('kind')->get() as $r) {
        $this->line("  {$r->kind}: {$r->c} (أقدم وحدة ".CarbonImmutable::parse($r->oldest)->setTimezone(config('app.timezone'))->format('m/d H:i').')');
    }
    $this->line('يُرسل الآن (محجوزة): '.WhatsappOutbox::where('status', 'sending')->count());
    $this->line('آخر 5 فشلت:');
    foreach (WhatsappOutbox::where('status', 'failed')->latest('id')->take(5)->get() as $m) {
        $this->line("  {$m->kind} · ".$m->updated_at?->setTimezone(config('app.timezone'))->format('m/d H:i').' · '.mb_substr((string) $m->error, 0, 120));
    }

    return 0;
})->purpose('Show why WhatsApp messages are or are not being sent (read only)');

Schedule::command('tenants:each', ['whatsapp:reminders', '--timeout=240'])->everyMinute()->withoutOverlapping(5);
// Each linked phone is checked on its own: a stopped session is restarted, one down for long is reported.
Artisan::command('whatsapp:watch', function (LineWatch $watch) {
    foreach ($watch->check() as $line => $state) {
        $this->line("{$line}: {$state}");
    }

    return 0;
})->purpose('Restart a stopped WhatsApp phone session and report one that stays down');

Schedule::command('tenants:each', ['whatsapp:watch', '--timeout=120'])->everyFiveMinutes()->withoutOverlapping(5);
Schedule::command('tenants:each', ['whatsapp:scan', '--timeout=540'])->everyFifteenMinutes()->withoutOverlapping(10);
// In the background so the pauses between messages never hold up the other scheduled tasks.
// One run per phone, each with its own lock: the subscribers' phone never waits for the commands' phone.
Schedule::command('tenants:each', ['whatsapp:dispatch --line=main', '--timeout=480'])->everyMinute()->withoutOverlapping(10)->runInBackground();
Schedule::command('tenants:each', ['whatsapp:dispatch --line=notify', '--timeout=480'])->everyMinute()->withoutOverlapping(10)->runInBackground();
