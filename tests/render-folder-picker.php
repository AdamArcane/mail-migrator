<?php
require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$mailboxes = [];
foreach (['Projects', 'Projects/One', 'Projects/Group/Two', 'Projects/Group/Three', 'Other & "quoted"'] as $name) $mailboxes[] = ['name' => $name, 'delimiter' => '/', 'selectable' => true];
$nodes = App\Support\SourceFolders::tree($mailboxes);
$html = '<form><div data-folder-conflict-notice hidden><strong data-folder-conflict-count></strong>'
    .'<button type="button" data-review-folder-conflict>Review folder conflicts</button></div>'
    .'<details class="migration-panel-section" data-folder-picker><summary><span data-folder-heading-count></span></summary>'
    .'<input data-destination-root><input type="hidden" data-folder-overrides>'
    .'<div data-folder-search-controls hidden><input type="search" data-folder-search><button type="button" data-folder-search-clear>Clear search</button></div><p data-folder-search-results></p>'
    .'<button type="button" data-folder-action="all">All</button><button type="button" data-folder-action="none">None</button>'
    .'<button type="button" data-folder-action="invert">Invert</button><p data-folder-count></p>'
    .view('source-folder-tree', ['nodes' => $nodes, 'selectedFolders' => ['Projects/One']])->render().'</details></form>';
echo $html;
