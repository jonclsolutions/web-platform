<?php
/**
 * @file Controller.php
 * @path app/Http/Controllers/Controller.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Base class of every API controller: the API envelope (RespondsWithData) and the
 *   data of the admin charts and reports (RespondsWithReport).
 */

namespace App\Http\Controllers;

use App\Traits\RespondsWithData;
use App\Traits\RespondsWithReport;

abstract class Controller
{
    use RespondsWithData;
    use RespondsWithReport;
}
