<?php
/**
 * @file KbPlatformContentCommand.php
 * @path app/Apps/Web/Console/KbPlatformContentCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Replaces the whole public knowledge base with the shipped content about how our
 *   platform is run (WebKbSystemContent) - for an installation whose knowledge base was edited in
 *   the administration (the release migration keeps such content). Asks for confirmation unless
 *   --force; writes a row to the web log (who: system, from the server console).
 * @usage php artisan web:kb-platform-content [--force]
 *   on the server: docker compose exec app php artisan web:kb-platform-content
 * @dependencies WebKbSystemContent, WebLog
 */

namespace App\Apps\Web\Console;

use App\Apps\Web\Models\WebLog;
use App\Apps\Web\Support\WebKbSystemContent;
use Illuminate\Console\Command;

class KbPlatformContentCommand extends Command
{
    /** @var string */
    protected $signature = 'web:kb-platform-content
        {--force : Replace without asking}';

    /** @var string */
    protected $description = 'Replace the public knowledge base with the shipped content about the platform (administration, security, backups, support ...)';

    /**
     * @description Confirms, installs the content and logs it.
     * @return int
     */
    public function handle(): int
    {
        $edited = !WebKbSystemContent::untouched();
        $question = $edited
            ? 'The knowledge base was edited in the administration. Replace ALL its blocks (and remove their images) with the platform content?'
            : 'Replace the knowledge base with the platform content?';
        if (!$this->option('force') && !$this->confirm($question)) {
            $this->line('Nothing changed.');
            return self::SUCCESS;
        }

        $written = WebKbSystemContent::install();

        WebLog::create([
            'origin'               => 'cli',
            'event_type'           => 'update',
            'module'               => 'Web',
            'description'          => "Replaced the knowledge base with the platform content: {$written['blocks']} blocks",
            'affected_entity_type' => 'WebKbSection',
            'affected_entity_id'   => null,
            'user_id'              => null,
            'context_data'         => ['command' => 'web:kb-platform-content'] + $written,
            'user_id_plain'        => '0',
            'user_plain'           => 'system',
        ]);

        $this->info("Knowledge base replaced: {$written['blocks']} blocks, {$written['items']} sub-blocks.");
        return self::SUCCESS;
    }
}
