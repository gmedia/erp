<?php

namespace App\Services\Assistant\Tools;

use RuntimeException;

/** Tool yang diminta model tidak terdaftar di ToolRegistry. */
class ToolNotFoundException extends RuntimeException {}
