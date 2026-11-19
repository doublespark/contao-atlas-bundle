<?php

declare(strict_types=1);

// v0.10. The 301s the API leaves when it changes a page's address, on a site without terminal42/contao-url-rewrite (with it, the rules go into
// tl_url_rewrite instead). Answered by Doublespark\ContaoAtlasBundle\EventListener\RedirectListener. Own table, so tl_page is not altered.
// Created by contao:migrate (or the install tool) after the bundle is installed.
// source_path and target_path are paths with a leading slash, as the public address has them (URL prefix and suffix included).
// host is the site root's dns, or '' for any host. status_code 301 is on; 0 means switched off (kept for the record, never deleted by the API).
$GLOBALS['TL_DCA']['tl_atlas_redirect'] = [
    'config' => [
        'sql' => [
            'keys' => [
                'id' => 'primary',
                'source_path' => 'index',
                'target_path' => 'index',
            ],
        ],
    ],
    'fields' => [
        'id' => ['sql' => 'int(10) unsigned NOT NULL auto_increment'],
        'tstamp' => ['sql' => "int(10) unsigned NOT NULL default '0'"],
        'host' => ['sql' => "varchar(255) NOT NULL default ''"],
        'source_path' => ['sql' => "varchar(255) NOT NULL default ''"],
        'target_path' => ['sql' => "varchar(255) NOT NULL default ''"],
        'status_code' => ['sql' => "smallint(5) unsigned NOT NULL default '301'"],
        'page_id' => ['sql' => "int(10) unsigned NOT NULL default '0'"],
        'created' => ['sql' => "int(10) unsigned NOT NULL default '0'"],
    ],
];
