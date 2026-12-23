<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Adds a guide's group pages (the Food Guide's food groups, the Evidence
 * Library's body systems) to WordPress's own XML sitemap (/wp-sitemap.xml).
 * One instance per guide; see YourPWR_Guide_Routing::register_sitemap(). Loaded
 * only from there, because WP_Sitemaps_Provider only exists once WordPress has
 * built its sitemap system. (The file keeps its first name, from when only the
 * Food Guide used it.)
 */
class YourPWR_Food_Guide_Sitemap extends WP_Sitemaps_Provider
{
    /** @var callable */
    private $urls;

    public function __construct(string $name, callable $urls)
    {
        $this->name        = $name;
        $this->object_type = $name;
        $this->urls        = $urls;
    }

    public function get_url_list($page_num, $object_subtype = '')
    {
        $list = [];
        foreach ((array) call_user_func($this->urls) as $url) {
            $list[] = ['loc' => $url];
        }

        return $list;
    }

    public function get_max_num_pages($object_subtype = '')
    {
        return call_user_func($this->urls) ? 1 : 0;
    }
}
