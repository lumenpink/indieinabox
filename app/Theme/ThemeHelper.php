<?php

declare(strict_types=1);

namespace Indieinabox\Theme;

use Indieinabox\Core\Database;
use Indieinabox\Localization\Translator;
use Indieinabox\Page\Page;
use Indieinabox\Support\TextParser;
use Indieinabox\Taxonomy\KindHelper;

/**
 * Class ThemeHelper
 * Provides autonomous methods for themes to retrieve standard markup for pages,
 * abstracting away the low-level logic of metadata, interactions, syndication, etc.
 */
class ThemeHelper
{
    /**
     * Renders the post metadata HTML (date, tags, shortlinks, interactions summary).
     */
    public static function getMetadataHtml(Page $page): string
    {
        // Only show date metadata when the page has a real author-assigned date
        // and it is not a structural kind.
        $showMetadata = !in_array($page->kind, ['page', 'home', 'generic'], true)
            && !empty($page->isodate)
            && $page->localizeddate !== 'Saturday, January 1 of 2001, 00:00 UTC';

        if (!$showMetadata && empty($page->metadata->version)) {
            return '';
        }

        $container = \Indieinabox\Core\Container::getInstance();
        $site = $container->has(\Indieinabox\Site\Site::class) ? $container->get(\Indieinabox\Site\Site::class) : ($GLOBALS['site'] ?? null);
        $defaultLang = $site->localization->defaultLang ?? 'en';
        $pageLang = $page->lang ?? $defaultLang;
        $langPrefix = ($pageLang === $defaultLang) ? '' : $pageLang . '/';

        $html = '<div class="post-metadata">';

        if ($showMetadata) {
            // Line 1: [TIPO] - Data
            $html .= '<div class="meta-line-1">';
            $html .= KindHelper::kindLink($page, $page->kind);
            $formattedDate = $page->kind === 'photo' ? date('Y-m-d', strtotime($page->isodate)) : $page->localizeddate;
            $html .= ' - <a href="' . $page->relpath . ltrim($page->slug, '/') . '" class="u-url"><time class="dt-published" datetime="' . $page->isodate . '">' . $formattedDate . '</time></a>';
            $html .= '</div>';

            // Line 2: Shortlink - Likes / Reposts / Replies
            $likes = KindHelper::getInteractions($page, 'like');
            $reposts = KindHelper::getInteractions($page, 'repost');
            $replies = KindHelper::getInteractions($page, 'reply');

            $interactionParts = [];
            if (count($likes) > 0) {
                $interactionParts[] = '<a href="' . $page->relpath . ltrim($page->slug, '/') . '/interactions#likes" style="color: inherit; text-decoration: none;">' . count($likes) . ' ' . Translator::translatePlural('Like', 'Likes', count($likes)) . '</a>';
            }
            if (count($reposts) > 0) {
                $interactionParts[] = '<a href="' . $page->relpath . ltrim($page->slug, '/') . '/interactions#reposts" style="color: inherit; text-decoration: none;">' . count($reposts) . ' ' . Translator::translatePlural('Repost', 'Reposts', count($reposts)) . '</a>';
            }
            if (count($replies) > 0) {
                $interactionParts[] = '<a href="' . $page->relpath . ltrim($page->slug, '/') . '#interactions" style="color: inherit; text-decoration: none;">' . count($replies) . ' ' . Translator::translatePlural('Reply', 'Replies', count($replies)) . '</a>';
            }

            $hasShortlink = !empty($page->shortlink);
            $hasInteractions = !empty($interactionParts);

            if ($hasShortlink || $hasInteractions) {
                $html .= '<div class="meta-line-2" style="margin-left: 0.6em;">';
                if ($hasShortlink) {
                    $html .= '<a href="' . htmlspecialchars($page->shortlink) . '" style="color: inherit; text-decoration: none; opacity: 0.8;">🔗</a>';
                    if ($hasInteractions) {
                        $html .= ' - ';
                    }
                }
                if ($hasInteractions) {
                    $html .= implode(' / ', $interactionParts);
                }
                $html .= '</div>';
            }

            // Line 3: Tags
            if (!empty($page->tags)) {
                /** @var array<int|string, mixed> $rawTags */
                $rawTags = $page->tags;
                $tags = [];
                foreach ($rawTags as $tag) {
                    if (is_array($tag)) {
                        $tag = implode('-', array_filter(array_map('strval', $tag)));
                    }
                    if (is_scalar($tag)) {
                        $trimmed = trim((string) $tag);
                        if ($trimmed !== '' && $trimmed !== 'No Tag') {
                            $tags[] = $trimmed;
                        }
                    }
                }
                if (!empty($tags)) {
                    $html .= '<div class="meta-line-3" style="margin-left: 0.6em;">';
                    foreach ($tags as $tag) {
                        $html .= '<a href="' . $page->relpath . $langPrefix . 'tag/' . TextParser::slugize($tag) . '/" class="p-category">#' . htmlspecialchars($tag) . '</a>&#32;';
                    }
                    $html .= '</div>';
                }
            }

            // Custom Garden Fields (if any, append to line 2 or create new block)
            if ($page->kind === 'garden' || $page->kind === 'jardim') {
                $rawFlowerbed = isset($page->metadata->flowerbed) ? $page->metadata->flowerbed : [Translator::translate('general', $page->lang ?? null)];
                $confidence = $page->metadata->confidence ?? 'possible';
                if (!in_array($confidence, ['certain', 'likely', 'possible', 'unlikely', 'impossible'])) {
                    $confidence = 'unknown';
                }

                $maturity = $page->metadata->maturity ?? 'sprout';
                if (!in_array($maturity, ['sprout', 'seedling', 'tree', 'wilted', 'stone'])) {
                    $maturity = 'unknown';
                }

                $importance = $page->metadata->importance ?? 'trivial';
                if (!in_array($importance, ['trivial', 'minor', 'moderate', 'major', 'critical'])) {
                    $importance = 'unknown';
                }

                $flowerbedLinks = [];
                /** @var array<int|string, mixed> $rawFlowerbed */
                foreach ($rawFlowerbed as $fb) {
                    if (is_array($fb)) {
                        $fb = implode('-', array_filter(array_map('strval', $fb)));
                    }
                    if (is_scalar($fb)) {
                        $fbStr = trim((string) $fb);
                        if ($fbStr !== '') {
                            $flowerbedLinks[] = '<a href="' . $page->relpath . $langPrefix . 'flowerbed/' . TextParser::slugize($fbStr) . '/">' . htmlspecialchars(Translator::translate($fbStr, $pageLang)) . '</a>';
                        }
                    }
                }
                $html .= '<div class="meta-garden-fields" style="margin-left: 0.6em;">';
                $html .= ' • ' . Translator::translate('Flowerbed', $pageLang) . ': ' . implode(', ', $flowerbedLinks) . '<br>';
                $html .= ' • ' . Translator::translate('Confidence', $pageLang) . ': ' . htmlspecialchars(Translator::translate($confidence, $pageLang)) . '<br>';
                $html .= ' • ' . Translator::translate('Maturity', $pageLang) . ': ' . htmlspecialchars(Translator::translate($maturity, $pageLang)) . '<br>';
                $html .= ' • ' . Translator::translate('Importance', $pageLang) . ': ' . htmlspecialchars(Translator::translate($importance, $pageLang));
                $html .= '</div>';
            }
        }

        // Versioning badge and link to history
        if (!empty($page->metadata->version)) {
            $versionTag = htmlspecialchars((string) $page->metadata->version);
            $historyCount = isset($page->metadata->version_count) ? ' (' . (int) $page->metadata->version_count . ')' : '';
            $historyUrl = $page->relpath . ltrim($page->slug, '/') . '/history/';
            $html .= '<div class="meta-version" style="margin-left: 0.6em; margin-top: 0.3em; font-size: 0.9em; opacity: 0.9;">';
            $html .= '🏷️ <strong>' . Translator::translate('Version', $pageLang) . ':</strong> <code>' . $versionTag . '</code> · <a href="' . $historyUrl . '" class="version-history-link">📜 ' . Translator::translate('History', $pageLang) . $historyCount . '</a>';
            $html .= '</div>';
        }

        $html .= '</div>';

        return $html;
    }

    /**
     * Renders a MediaWiki-style warning banner when viewing an old historical snapshot.
     */
    public static function getOldVersionNotice(Page $page): string
    {
        if (empty($page->metadata->is_old_version)) {
            return '';
        }

        $versionTag = htmlspecialchars((string) ($page->metadata->version ?? 'antiga'));
        $date = htmlspecialchars((string) ($page->metadata->old_version_date ?? ''));
        $pageLang = $page->lang ?? 'pt';

        $notice = '<div class="wiki-revision-notice" role="alert" style="margin-bottom: 1.5em; padding: 1em; border-left: 4px solid var(--accent, #e36209); background: var(--notice-bg, rgba(227, 98, 9, 0.08)); border-radius: 4px;">';
        $notice .= '<strong>⚠️ ' . Translator::translate('This is an old version of this page', $pageLang) . '</strong>';
        if ($date !== '') {
            $notice .= ' (' . Translator::translate('edited on', $pageLang) . ' <code>' . $date . '</code> — <code>' . $versionTag . '</code>).';
        }
        $notice .= '<br><a href="../../">← ' . Translator::translate('Go to the most recent version', $pageLang) . '</a> · <a href="../../history/">' . Translator::translate('View revision history', $pageLang) . '</a>';
        $notice .= '</div>';

        return $notice;
    }

    /**
     * Renders Indieweb properties context (e.g. in-reply-to, like-of, rsvp)
     */
    public static function getIndieWebContext(Page $page): string
    {
        $indiewebProps = [
            'in_reply_to' => ['class' => 'u-in-reply-to', 'label' => 'In reply to'],
            'like_of' => ['class' => 'u-like-of', 'label' => 'Liked'],
            'repost_of' => ['class' => 'u-repost-of', 'label' => 'Reposted'],
            'bookmark_of' => ['class' => 'u-bookmark-of', 'label' => 'Bookmarked'],
            'watch_of' => ['class' => 'u-watch-of', 'label' => 'Watched'],
            'read_of' => ['class' => 'u-read-of', 'label' => 'Read'],
            'listen_of' => ['class' => 'u-listen-of', 'label' => 'Listened to'],
        ];

        $html = '<div class="indieweb-context" style="margin-bottom: 1em; font-size: 0.9em; opacity: 0.8;">';
        $hasProps = false;

        foreach ($indiewebProps as $prop => $data) {
            if (!empty($page->metadata->$prop)) {
                $hasProps = true;
                $html .= '<div class="context-item">';
                $html .= '<span class="context-label">' . Translator::translate($data['label']) . ':</span> ';
                $html .= '<a href="' . htmlspecialchars($page->metadata->$prop) . '" class="' . $data['class'] . '">' . htmlspecialchars($page->metadata->$prop) . '</a>';
                $html .= '</div>';
            }
        }

        if (!empty($page->metadata->rsvp)) {
            $hasProps = true;
            $html .= '<div class="context-item">';
            $html .= '<span class="context-label">RSVP:</span> ';
            $html .= '<data class="p-rsvp" value="' . htmlspecialchars($page->metadata->rsvp ?? '') . '">' . htmlspecialchars($page->metadata->rsvp ?? '') . '</data>';
            $html .= '</div>';
        }

        $html .= '</div>';

        return $hasProps ? $html : '';
    }

    /**
     * Renders AI Translation Notice if present
     */
    public static function getAITranslationNotice(Page $page): string
    {
        $hasAiNotice = (isset($page->metadata->translated_by_ia) && $page->metadata->translated_by_ia !== false)
            || (isset($page->metadata->translated_by) && in_array($page->metadata->translated_by, ['ai', 'ia'], true));

        if ($hasAiNotice) {
            $html = '<div class="ai-translation-notice" style="background: rgba(0,0,0,0.05); padding: 1em; border-left: 4px solid var(--accent); margin-bottom: 2em; font-size: 0.9em; font-style: italic;">';

            $provider = !empty($page->metadata->translation_ai_provider) ? htmlspecialchars((string) $page->metadata->translation_ai_provider) : null;
            $model = !empty($page->metadata->translation_ai_model) ? htmlspecialchars((string) $page->metadata->translation_ai_model) : null;
            $srcLang = !empty($page->metadata->translation_source_lang) ? htmlspecialchars((string) $page->metadata->translation_source_lang) : null;

            if ($page->metadata->translated_by_ia === 'revised') {
                $msg = '✓ ' . Translator::translate('This page was automatically translated by AI and revised by a human.');
            } else {
                $msg = '🤖 ' . Translator::translate('This page was automatically translated by AI');
                if ($provider !== null) {
                    $msg .= ' (' . $provider . ($model !== null ? ' - ' . $model : '') . ')';
                }
                if ($srcLang !== null) {
                    $msg .= ' ' . Translator::translate('from') . ' ' . strtoupper($srcLang);
                }
                $msg .= '.';
            }

            $html .= $msg . '</div>';
            return $html;
        }

        return '';
    }

    /**
     * Renders Syndication Links (Also on...)
     */
    public static function getSyndicationLinks(Page $page): string
    {
        if (empty($page->metadata->syndication)) {
            return '';
        }

        $html = '<div class="syndication-links" style="margin-top: 1.5em; font-size: 0.9em; opacity: 0.8;">';
        $html .= Translator::translate('Also on') . ':';

        $syndications = is_array($page->metadata->syndication) ? $page->metadata->syndication : [$page->metadata->syndication];
        foreach ($syndications as $synd) {
            $domain = parse_url($synd, PHP_URL_HOST) ?? $synd;
            $html .= ' <a href="' . htmlspecialchars($synd) . '" class="u-syndication" rel="syndication" style="margin-left: 0.5em;">' . htmlspecialchars($domain) . '</a>';
        }

        $html .= '</div>';
        return $html;
    }

    /**
     * Renders Interactions (Likes, Reposts, Replies)
     */
    public static function getInteractionsHtml(Page $page): string
    {
        $likes = KindHelper::getInteractions($page, 'like');
        $reposts = KindHelper::getInteractions($page, 'repost');
        $replies = KindHelper::getInteractions($page, 'reply');

        if (count($likes) === 0 && count($reposts) === 0 && count($replies) === 0) {
            return '';
        }

        $html = '<div id="interactions" class="post-interactions" style="margin-top: 1em; border-top: 1px solid var(--accent); padding-top: 0.5em; font-size: 0.85em; opacity: 0.9;">';

        if (count($likes) > 0 || count($reposts) > 0) {
            $html .= '<div style="margin-bottom: 1em; font-size: 1.1em;">';
            if (count($likes) > 0) {
                $html .= '<a href="' . $page->relpath . ltrim($page->slug, '/') . '/interactions#likes" style="color: inherit; text-decoration: none; margin-right: 1em;">';
                $html .= '<strong>' . count($likes) . '</strong> ' . Translator::translatePlural('Like', 'Likes', count($likes));
                $html .= '</a>';
            }
            if (count($reposts) > 0) {
                $html .= '<a href="' . $page->relpath . ltrim($page->slug, '/') . '/interactions#reposts" style="color: inherit; text-decoration: none;">';
                $html .= '<strong>' . count($reposts) . '</strong> ' . Translator::translatePlural('Repost', 'Reposts', count($reposts));
                $html .= '</a>';
            }
            $html .= '</div>';
        }

        if (count($replies) > 0) {
            $html .= '<div style="margin-top: 1.5em; width: 100%;">';
            $html .= '<h3 style="margin-bottom: 1em; font-size: 1.1em;">' . count($replies) . ' ' . Translator::translatePlural('Reply', 'Replies', count($replies)) . '</h3>';
            $html .= '<div style="margin-left: 0.5em;">';
            foreach ($replies as $reply) {
                $html .= '<div class="p-comment h-cite" id="reply-' . md5($reply['url']) . '" style="margin-bottom: 1.5em; padding-left: 10px; border-left: 2px solid var(--accent);">';
                $html .= '<div style="margin-bottom: 0.3em;">';
                $html .= '<strong><a class="p-author h-card" href="' . htmlspecialchars($reply['url']) . '" rel="nofollow">' . htmlspecialchars($reply['author_name']) . '</a></strong>';

                $baseDir = str_ends_with($page->slug, '.html') ? dirname($page->slug) : rtrim($page->slug, '/');
                if ($baseDir === '.' || $baseDir === '\\') {
                    $baseDir = '';
                }
                $replyUrl = $page->relpath . ltrim($baseDir ? $baseDir . '/' : '', '/') . 'reply/' . md5($reply['url']) . '/';

                $html .= ' <a href="' . $replyUrl . '" style="margin-left: 10px; font-size: 0.85em; opacity: 0.7;">' . Translator::translate('Permalink') . '</a>';
                $html .= '</div>';
                $html .= '<a href="' . $replyUrl . '" style="color: inherit; text-decoration: none; display: block;">';
                $html .= '<div class="p-content" style="font-size: 0.95em; line-height: 1.4; opacity: 0.95;">';
                $html .= nl2br(htmlspecialchars($reply['interaction_content'] ?? ''));
                $html .= '</div></a></div>';
            }
            $html .= '</div></div>';
        }

        $isActivityPubEnabled = Database::getSetting('activitypub_enabled');
        if ($isActivityPubEnabled) {
            $siteFqdn = rtrim(Database::getSetting('fqdn') ?? 'http://localhost', '/');
            $postUrl = $siteFqdn . '/' . ltrim($page->slug, '/');
            $html .= '<div style="margin-top: 1.5em;">';
            $html .= '<a href="' . $page->relpath . 'interact?uri=' . urlencode($postUrl) . '" style="display: inline-block; padding: 0.4em 0.8em; background: var(--accent, #007bff); color: var(--bg, #fff); text-decoration: none; border-radius: 4px; font-size: 0.85em; font-weight: bold;">';
            $html .= Translator::translate('Interact via Fediverse');
            $html .= '</a>';
            $html .= '</div>';
        }

        $html .= '</div>';
        return $html;
    }

    /**
     * Renders a post snippet for list views (like indices and taxonomies).
     *
     * @param Page $contextPage The page where this list is being rendered (for relative paths).
     * @param Page $post The post being rendered.
     * @return string
     */
    public static function renderPostSnippet(Page $contextPage, Page $post): string
    {
        $displayMode = KindHelper::getKindConfig($post->kind)['display_mode'] ?? 'default';
        $html = '';

        if ($displayMode === 'full_content') {
            $formattedDate = $post->kind === 'photo' ? date('Y-m-d', strtotime($post->isodate)) : $post->localizeddate;
            $html .= '<div style="margin-bottom: 1em;">';
            $html .= '<div style="font-size:0.85em; opacity:0.75; margin-bottom: 0.5em;">=&gt; <a href="' . $contextPage->relpath . ltrim($post->slug, '/') . '">' . $formattedDate . '</a></div>';
            $html .= '<div style="border-left: 2px solid var(--fg); padding-left: 10px; margin-left: 10px;">';
            $content = preg_replace('/src="([^"]+)\.gif"/', 'src="$1_global.gif"', (string) $post->content);
            $html .= $content;
            $html .= '</div>';
            $html .= self::getInteractionsHtml($post);
            $html .= '</div>';
        } elseif ($displayMode === 'thumbnail_snippet') {
            $thumbSrc = '';
            if (preg_match('/src="([^"]+)\.gif"/', (string) $post->content, $matches)) {
                $thumbSrc = $matches[1] . '_thumb.gif';
            }
            $cleanContent = preg_replace('/<a[^>]*class="[^"]*dithered-image-link[^"]*"[^>]*>.*?<\/a>/is', '', (string) $post->content);
            $snippet = strip_tags($cleanContent);
            $snippet = html_entity_decode($snippet, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $snippet = trim(preg_replace('/\s+/', ' ', $snippet));
            if (mb_strlen($snippet) > 160) {
                $snippet = mb_substr($snippet, 0, 157) . '...';
            }

            $formattedDate = $post->kind === 'photo' ? date('Y-m-d', strtotime($post->isodate)) : $post->localizeddate;

            $html .= '<div style="display: flex; align-items: flex-start;">';
            $html .= '<div style="flex-shrink: 0; margin-right: 0.5em;">';
            $html .= '<span style="font-size:0.85em; opacity:0.75; margin-right: 0.5em;">' . $formattedDate . '</span> =&gt;';
            $html .= '</div>';

            if ($thumbSrc) {
                $html .= '<a href="' . $contextPage->relpath . ltrim($post->slug, '/') . '" style="flex-shrink: 0; margin-right: 0.5em; display: block;">';
                $html .= '<img src="' . htmlspecialchars($thumbSrc) . '" alt="Thumbnail" style="width: 4.5em; height: 4.5em; object-fit: cover; border-radius: 4px; margin: 0;">';
                $html .= '</a>';
            }

            $html .= '<a href="' . $contextPage->relpath . ltrim($post->slug, '/') . '" style="flex: 1; display: -webkit-box; -webkit-line-clamp: 4; -webkit-box-orient: vertical; overflow: hidden;">';
            $html .= htmlspecialchars($snippet);
            $html .= '</a>';
            $html .= '</div>';
        } else {
            $hasTitle = KindHelper::getKindConfig($post->kind)['has_title'] ?? true;
            $formattedDate = $post->kind === 'photo' ? date('Y-m-d', strtotime($post->isodate)) : $post->localizeddate;

            // Detect thumbnail if post has images
            $thumbSrc = '';
            if (preg_match('/src="([^"]+)\.(gif|jpg|png|webp)"/i', (string) $post->content, $imgMatches)) {
                $baseImg = preg_replace('/(_\d+|_global|_thumb)$/', '', $imgMatches[1]);
                $thumbSrc = $baseImg . '_thumb.gif';
            }

            $cleanContent = preg_replace('/<figure[^>]*class="[^"]*content-media[^"]*"[^>]*>.*?<\/figure>/is', '', (string) $post->content);
            $cleanContent = preg_replace('/<a[^>]*class="[^"]*dithered-image-link[^"]*"[^>]*>.*?<\/a>/is', '', $cleanContent);
            $cleanContent = preg_replace('/<img[^>]*>/i', '', $cleanContent);
            $snippet = strip_tags($cleanContent);
            $snippet = html_entity_decode($snippet, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $snippet = trim(preg_replace('/\s+/', ' ', $snippet));

            $postLink = $contextPage->relpath . ltrim($post->slug, '/');

            // If photo post with thumbnail, render thumbnail and link
            if ($post->kind === 'photo' || $thumbSrc) {
                $html .= '<div style="display: flex; align-items: center; margin-bottom: 0.5em;">';
                $html .= '<span style="font-size:0.85em; opacity:0.75; margin-right: 0.5em; flex-shrink: 0;">' . $formattedDate . '</span> ';
                $html .= '<span style="margin-right: 0.5em; flex-shrink: 0;">=&gt;</span> ';
                if ($thumbSrc) {
                    $html .= '<a href="' . $postLink . '" style="margin-right: 0.5em; flex-shrink: 0; display: inline-block;">';
                    $html .= '<img src="' . htmlspecialchars($thumbSrc) . '" alt="Thumbnail" style="width: 2.5em; height: 2.5em; object-fit: cover; border-radius: 4px; vertical-align: middle;">';
                    $html .= '</a> ';
                }

                $displayText = '';
                if (!empty($post->title) && $post->title !== 'Untitled') {
                    $displayText = html_entity_decode((string) $post->title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                } elseif ($snippet !== '') {
                    $displayText = $snippet;
                } else {
                    $displayText = 'Foto sem título publicada em ' . $formattedDate;
                }

                if (mb_strlen($displayText) > 60) {
                    $displayText = mb_substr($displayText, 0, 57) . '...';
                }

                $html .= '<a href="' . $postLink . '">' . htmlspecialchars($displayText) . '</a>';
                $html .= '</div>';
            } else {
                $html .= '<span style="font-size:0.85em; opacity:0.75; margin-right: 0.5em;">' . $formattedDate . '</span> ';
                if (!$hasTitle) {
                    if (mb_strlen($snippet) > 45) {
                        $snippet = mb_substr($snippet, 0, 42) . '...';
                    }
                    $html .= '=&gt; <a href="' . $postLink . '">' . htmlspecialchars($snippet) . '</a>';
                } else {
                    $title = html_entity_decode((string) $post->title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    if (mb_strlen($title) > 45) {
                        $title = mb_substr($title, 0, 42) . '...';
                    }
                    $html .= '=&gt; <a href="' . $postLink . '">' . htmlspecialchars($title) . '</a>';
                }
            }
        }

        return $html;
    }
}
