<?php
/** @var \Indieinabox\Page\Page $page */
/** @var \Indieinabox\Site\Site $site */
use Indieinabox\Theme\ThemeData;

$activeFooterLinks = $footerLinks ?? ($GLOBALS['footerLinks'] ?? []);


$baseUrl = rtrim($site->metadata->fqdn ?? '', '/');
$sitename = $site->metadata->sitename ?? 'IndieInABox';
$author = $site->metadata->author ?? '';
$lang = $page->lang ?? ($site->localization->defaultLang ?? 'pt');
?>
<footer role="contentinfo">
    <hr>
    <?= ThemeData::getKindLinks($page, $pages ?? null, $site) ?>
    <?= ThemeData::getFooterLinks($page, $activeFooterLinks) ?>
    
    <?= ThemeData::getCanonicalFooter($lang) ?>

    <div class="h-card p-author" style="display: none;">
        <a class="p-name u-url" rel="me" href="<?= htmlspecialchars($baseUrl) ?>"><?= htmlspecialchars($author ?: $sitename) ?></a>
        <img class="u-photo" src="<?= htmlspecialchars($baseUrl) ?>/media/default.png" alt="Author photo">
    </div>
</footer>

<?= ThemeData::getJsonLd($page, $site) ?>

