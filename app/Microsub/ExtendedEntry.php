<?php

declare(strict_types=1);

namespace Indieinabox\Microsub;

/**
 * Universal Post Object (Extended JF2 Entry)
 *
 * This class represents a unified structure for all posts retrieved
 * by the Microsub server, regardless of their origin (ActivityPub, Twtxt, RSS).
 * It safely encapsulates federated extensions into the `_indieinabox` namespace.
 */
class ExtendedEntry
{
    // Standard JF2 Core Properties
    public string $type = 'entry';
    public string $uid = '';
    public string $url = '';
    public string $published = '';
    /** @var array<string, mixed>|null */
    public ?array $author = null; // ['type' => 'card', 'name' => '...', 'photo' => '...']
    /** @var array<string, string> */
    public array $content = ['html' => '', 'text' => ''];
    /** @var array<int, string> */
    public array $category = [];

    // Extended Architecture Properties (_indieinabox)
    public string $network = 'unknown'; // 'activitypub', 'twtxt', 'rss', etc.
    public string $originServer = '';
    /** @var array<int, string> */
    public array $capabilities = []; // e.g. ['reply', 'like', 'repost']
    public ?string $contentWarning = null;
    /** @var array<string, mixed>|null */
    public ?array $poll = null;
    /** @var array<string, mixed>|null */
    public ?array $reels = null;
    /** @var array<int, array<string, mixed>|string>|null */
    public ?array $photos = null; // List of photos: [['url' => '...', 'alt' => '...', 'focal_point' => [x,y], 'blurhash' => '...']]
    /** @var array<string, mixed>|null */
    public ?array $quote = null; // Misskey quote renote: ['url' => '...', 'content' => '...', 'author' => '...']
    public ?string $reaction = null; // Misskey emoji reaction

    // Internal state
    public bool $isRead = false;

    /**
     * Serializes the object into a fully compliant JF2 array,
     * including the graceful degradation fallbacks.
     *
     * @return array<string, mixed>
     */
    public function toJF2Array(): array
    {
        $payload = [
            'type' => $this->type,
            'uid' => $this->uid,
            'url' => $this->url,
            'published' => $this->published,
            '_is_read' => $this->isRead,
        ];

        if (!empty($this->author)) {
            $payload['author'] = $this->author;
        }

        if (!empty($this->category)) {
            $payload['category'] = $this->category;
        }

        // Standard JF2 photo property if available
        if (!empty($this->photos)) {
            $photoUrls = array_map(function ($p) {
                return is_array($p) ? ($p['url'] ?? '') : (string) $p;
            }, $this->photos);
            $photoUrls = array_values(array_filter($photoUrls));
            if (!empty($photoUrls)) {
                $payload['photo'] = count($photoUrls) === 1 ? $photoUrls[0] : $photoUrls;
            }
        }

        // --- Graceful Degradation / Fallback rendering ---
        $htmlOut = $this->content['html'] ?? '';
        $textOut = $this->content['text'] ?? '';

        // Fallback for Content Warning (collapsible <details>)
        if (!empty($this->contentWarning)) {
            $htmlOut = sprintf(
                '<div class="cw-fallback"><details><summary>CW: %s</summary>%s</details></div>',
                htmlspecialchars($this->contentWarning),
                $htmlOut,
            );
            $textOut = sprintf('CW: %s. %s', $this->contentWarning, $textOut);
        }

        // Fallback for Photo Galleries
        if (!empty($this->photos)) {
            $galleryHtml = "\n<div class=\"photo-gallery-fallback\">\n";
            $galleryText = "\n\nPhotos:\n";
            foreach ($this->photos as $photo) {
                $url = is_array($photo) ? ($photo['url'] ?? '') : (string) $photo;
                $alt = is_array($photo) ? ($photo['alt'] ?? ($photo['name'] ?? '')) : '';
                if ($url !== '') {
                    $galleryHtml .= sprintf('<figure><img src="%s" alt="%s" /></figure>' . "\n", htmlspecialchars($url), htmlspecialchars($alt));
                    $galleryText .= sprintf('- %s %s' . "\n", $url, $alt !== '' ? '(' . $alt . ')' : '');
                }
            }
            $galleryHtml .= "</div>\n";
            // Append gallery only if not already present in HTML
            if (strpos($htmlOut, '<img') === false && strpos($htmlOut, '<figure') === false) {
                $htmlOut .= $galleryHtml;
                $textOut .= $galleryText;
            }
        }

        // Fallback for Reels/Stories
        if (!empty($this->reels) && isset($this->reels['url'])) {
            $videoUrl = htmlspecialchars($this->reels['url']);
            $videoPoster = !empty($this->reels['poster']) ? sprintf(' poster="%s"', htmlspecialchars($this->reels['poster'])) : '';
            $reelHtml = sprintf("\n<div class=\"reel-fallback\"><video src=\"%s\"%s controls playsinline loop></video></div>\n", $videoUrl, $videoPoster);
            if (strpos($htmlOut, '<video') === false) {
                $htmlOut .= $reelHtml;
                $textOut .= "\n\nReel/Video: " . $this->reels['url'] . "\n";
            }
        }

        // Fallback for Misskey Quote Posts (Renote with commentary)
        if (!empty($this->quote) && !empty($this->quote['url'])) {
            $quoteUrl = htmlspecialchars($this->quote['url']);
            $quoteContent = !empty($this->quote['content']) ? $this->quote['content'] : '';
            $quoteAuthor = !empty($this->quote['author']) ? htmlspecialchars($this->quote['author']) : $quoteUrl;
            $quoteHtml = sprintf(
                "\n<blockquote class=\"misskey-quote-fallback\" cite=\"%s\">\n<p><strong>Quoting <a href=\"%s\">%s</a>:</strong></p>\n<div>%s</div>\n</blockquote>\n",
                $quoteUrl,
                $quoteUrl,
                $quoteAuthor,
                $quoteContent,
            );
            $quoteText = sprintf("\n\nQuoting %s:\n%s\n", $quoteUrl, strip_tags($quoteContent));
            if (strpos($htmlOut, 'misskey-quote-fallback') === false) {
                $htmlOut .= $quoteHtml;
                $textOut .= $quoteText;
            }
        }

        // Fallback for Polls (render as list)
        if (!empty($this->poll) && isset($this->poll['options'])) {
            $htmlOut .= "\n<div class=\"poll-fallback\"><p><strong>Poll:</strong></p>\n<ul>\n";
            $textOut .= "\n\nPoll:\n";
            foreach ($this->poll['options'] as $opt) {
                $title = htmlspecialchars($opt['title'] ?? 'Option');
                $votes = (int) ($opt['votes'] ?? 0);
                $htmlOut .= sprintf('<li>%s (%d votes)</li>%s', $title, $votes, "\n");
                $textOut .= sprintf('- %s (%d votes)' . "\n", $title, $votes);
            }
            $htmlOut .= "</ul></div>\n";
        }

        $payload['content'] = [
            'html' => $htmlOut,
            'text' => $textOut,
        ];

        // --- Native Rich Metadata for Custom Clients ---
        $payload['_indieinabox'] = [
            'network' => $this->network,
            'origin_server' => $this->originServer,
            'capabilities' => $this->capabilities,
            'content_warning' => $this->contentWarning,
            'poll' => $this->poll,
            'reels' => $this->reels,
            'photos' => $this->photos,
            'quote' => $this->quote,
            'reaction' => $this->reaction,
        ];

        return array_filter($payload, function ($val) {
            return $val !== null;
        });
    }
}
