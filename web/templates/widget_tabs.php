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
/*
 * The counts are scoped the same way the two lists are, so a subscriber's tabs count their
 * own rows and not the whole box's. A zero is left off rather than shown: "Business cards 0"
 * on a fresh install reads like something failed to load.
 */
$tabOwner = class_exists('BillingRoleBridge') ? BillingRoleBridge::listOwnerExtension() : null;
$widgetCount = class_exists('WebWidgetService') ? WebWidgetService::countWidgets($tabOwner) : 0;
$cardCount = class_exists('BusinessCardService') ? BusinessCardService::countCards($tabOwner) : 0;

$widgetTab = ['label' => t('sidebar.item_web_widgets'), 'icon' => 'fa-headset', 'href' => '/web-widgets'];
$cardTab = ['label' => t('cards.title'), 'icon' => 'fa-id-card', 'href' => '/business-cards'];
if ($widgetCount > 0) {
    $widgetTab['badge'] = (string) $widgetCount;
}
if ($cardCount > 0) {
    $cardTab['badge'] = (string) $cardCount;
}

echo uiTabs(['widgets' => $widgetTab, 'cards' => $cardTab], $activeTab ?? 'widgets');
