<?php
/**
 * Loads the archive template (theme-overridable) with the catalog prepared by Catalog::archive_template().
 */

use ProfilePress\Core\LMS\Catalog\Catalog;
use ProfilePress\Core\LMS\Frontend;

if ( ! defined('ABSPATH')) {
    exit;
}

echo Frontend::render('archive', Catalog::get_archive_vars());
