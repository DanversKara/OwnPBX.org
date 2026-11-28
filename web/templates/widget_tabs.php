<?php
/**
 * The Web widgets / Business cards tab row, rendered by both pages.
 *
 * They were two sidebar entries, which put the cards somewhere nobody looked. One entry and
 * two tabs reads as one place.
 *
 * The tabs are plain links, not panes. Each half has its own controller and its own POST
 * handling, and folding both into one request would have meant merging that too - for a
 * page that is already long, and for no gain the reader can see.
 *
 * @var string $activeTab 'widgets' or 'cards'
 */
echo uiTabs([
    'widgets' => ['label' => t('sidebar.item_web_widgets'), 'icon' => 'fa-headset', 'href' => '/web-widgets'],
    'cards'   => ['label' => t('cards.title'), 'icon' => 'fa-id-card', 'href' => '/business-cards'],
], $activeTab ?? 'widgets');
