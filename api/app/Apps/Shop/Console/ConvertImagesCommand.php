<?php

/**
 * @file ConvertImagesCommand.php
 * @path app/Apps/Shop/Console/ConvertImagesCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description `php artisan shop:convert-images` - converts the photos of the products uploaded before the conversion existed
 *   (ProductImages::convertOld()): smaller files without the place where they were taken. Scheduled every night, it does nothing once all are done.
 * @dependencies ProductImages
 */

namespace App\Apps\Shop\Console;

use App\Apps\Shop\Services\ProductImages;
use Illuminate\Console\Command;

class ConvertImagesCommand extends Command
{
    /** @var string Signature of the command. */
    protected $signature = 'shop:convert-images {--limit=300 : Most files of one run}';

    /** @var string Description of the command. */
    protected $description = 'Converts older photos of the products to WebP without the hidden data of the photo.';

    /**
     * @description Runs the conversion and prints the numbers.
     * @return int Exit code.
     */
    public function handle(): int
    {
        $result = ProductImages::convertOld(max(1, (int) $this->option('limit')));
        $this->info("Converted: {$result['converted']}, left as they are: {$result['failed']}.");

        return self::SUCCESS;
    }
}
