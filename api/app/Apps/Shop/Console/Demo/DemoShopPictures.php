<?php

/**
 * @file DemoShopPictures.php
 * @path app/Apps/Shop/Console/Demo/DemoShopPictures.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Simple pictures of the demo goods, drawn by the application - no foreign photo is a part of the release.
 */

namespace App\Apps\Shop\Console\Demo;

use App\Apps\Shop\Services\ProductImages;
use Illuminate\Support\Facades\Storage;

final class DemoShopPictures
{
    /** @description Start of the names of the files. */
    public const PREFIX = 'demo-';

    /** @description Side of the drawing and of the picture (drawn bigger, so the edges are smooth). */
    private const DRAWN = 1600;
    private const SIDE = 800;

    /** @description Shapes in a square of 100: polygons ['p', points], ellipses ['e', x, y, width, height]; "-" = in the colour of the background, "+" = darker. */
    private const SHAPES = [
        'shirt'    => [['p', [30, 22, 42, 18, 58, 18, 70, 22, 88, 40, 77, 50, 70, 44, 70, 84, 30, 84, 30, 44, 23, 50, 12, 40]], ['e-', 50, 18, 18, 12]],
        'hoodie'   => [['p', [30, 28, 70, 28, 88, 70, 78, 74, 70, 52, 70, 86, 30, 86, 30, 52, 22, 74, 12, 70]], ['e+', 50, 26, 30, 24], ['e-', 50, 29, 16, 15], ['p+', [38, 62, 62, 62, 66, 76, 34, 76]]],
        'mug'      => [['e', 72, 52, 28, 32], ['e-', 72, 52, 16, 20], ['p', [28, 28, 68, 28, 66, 80, 30, 80]], ['e+', 48, 28, 40, 8]],
        'backpack' => [['e+', 50, 22, 20, 18], ['e-', 50, 23, 12, 12], ['e', 50, 38, 48, 36], ['p', [26, 38, 74, 38, 76, 84, 24, 84]], ['p+', [32, 58, 68, 58, 68, 78, 32, 78]]],
        'book'     => [['p', [28, 18, 74, 18, 74, 82, 28, 82]], ['p+', [28, 18, 36, 18, 36, 82, 28, 82]], ['p-', [44, 32, 66, 32, 66, 38, 44, 38]]],
        'soap'     => [['e', 50, 54, 64, 40], ['e+', 50, 54, 44, 24]],
        'candle'   => [['e+', 50, 22, 8, 16], ['p', [34, 36, 66, 36, 66, 82, 34, 82]], ['p-', [40, 52, 60, 52, 60, 68, 40, 68]]],
        'lamp'     => [['p', [36, 18, 64, 18, 78, 48, 22, 48]], ['p+', [48, 48, 52, 48, 52, 80, 48, 80]], ['e+', 50, 82, 36, 8]],
        'poster'   => [['p', [26, 14, 74, 14, 74, 86, 26, 86]], ['e-', 50, 42, 28, 28], ['p+', [26, 86, 44, 56, 56, 70, 64, 60, 74, 86]]],
    ];

    /**
     * @description Draws a picture and stores it among the pictures of the goods.
     * @param string $name Name of the file without the prefix and the extension.
     * @param string $shape Key of SHAPES.
     * @param array{0: int, 1: int, 2: int} $colour Red, green, blue.
     * @return string Name of the file.
     */
    public static function store(string $name, string $shape, array $colour): string
    {
        $drawing = imagecreatetruecolor(self::DRAWN, self::DRAWN);
        $colours = [
            ''  => imagecolorallocate($drawing, ...$colour),
            '+' => imagecolorallocate($drawing, ...array_map(fn (int $part) => (int) ($part > 60 ? $part * 0.72 : $part + 45), $colour)),
            '-' => imagecolorallocate($drawing, 238, 238, 234),
        ];
        imagefill($drawing, 0, 0, $colours['-']);
        $scale = fn (int|float $value) => (int) round($value * self::DRAWN / 100);
        foreach (self::SHAPES[$shape] as $part) {
            $tone = $colours[substr($part[0], 1)];
            $part[0][0] === 'p' ? imagefilledpolygon($drawing, array_map($scale, $part[1]), $tone) : imagefilledellipse($drawing, ...[...array_map($scale, array_slice($part, 1)), $tone]);
        }
        $picture = imagescale($drawing, self::SIDE, self::SIDE, IMG_BICUBIC);
        ob_start();
        imagewebp($picture, null, 85);
        $file = self::PREFIX . $name . '.webp';
        Storage::disk('public')->put(ProductImages::FOLDER . $file, (string) ob_get_clean());

        return $file;
    }
}
