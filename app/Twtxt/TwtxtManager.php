<?php

declare(strict_types=1);

namespace Indieinabox\Twtxt;

use DateTimeImmutable;
use Indieinabox\Core\Container;
use Indieinabox\Entry\Entry;
use Indieinabox\Services\Contracts\MicrosubFilterServiceInterface;

/**
 * Class TwtxtManager
 */
class TwtxtManager
{
    private ?MicrosubFilterServiceInterface $filterService = null;
    /** @var array<string, bool> */
    private array $mutedNicks = [];
    /** @var array<string, bool> */
    private array $mutedUrls = [];
    /** @var array<string, bool> */
    private array $mutedKeywords = [];

    public function __construct(?MicrosubFilterServiceInterface $filterService = null)
    {
        if ($filterService !== null) {
            $this->filterService = $filterService;
        } elseif (class_exists(Container::class) && Container::getInstance()->has(MicrosubFilterServiceInterface::class)) {
            $this->filterService = Container::getInstance()->get(MicrosubFilterServiceInterface::class);
        }
    }

    public function getFilterService(): ?MicrosubFilterServiceInterface
    {
        return $this->filterService;
    }

    public function setFilterService(?MicrosubFilterServiceInterface $filterService): void
    {
        $this->filterService = $filterService;
    }

    public function muteNick(string $nick): void
    {
        $this->mutedNicks[strtolower(trim($nick))] = true;
    }

    public function muteUrl(string $url): void
    {
        $this->mutedUrls[rtrim(strtolower(trim($url)), '/')] = true;
    }

    public function muteKeyword(string $keyword): void
    {
        $this->mutedKeywords[strtolower(trim($keyword))] = true;
    }

    public function isEntryFiltered(Entry $entry): bool
    {
        $authorName = strtolower(trim($entry->getAuthor()['name'] ?? ''));
        if ($authorName !== '' && isset($this->mutedNicks[$authorName])) {
            return true;
        }

        $sourceUrl = rtrim(strtolower(trim($entry->getSourceUrl())), '/');
        if ($sourceUrl !== '' && isset($this->mutedUrls[$sourceUrl])) {
            return true;
        }

        $content = strtolower($entry->getRawContent() . ' ' . $entry->getContent());
        foreach (array_keys($this->mutedKeywords) as $keyword) {
            if ($keyword !== '' && str_contains($content, $keyword)) {
                return true;
            }
        }

        if ($this->filterService !== null) {
            $payload = [
                'name' => $entry->getTitle() ?? '',
                'summary' => $entry->getSummary() ?? '',
                'content' => $entry->getRawContent(),
                'author' => $entry->getAuthor(),
                'url' => $entry->getSourceUrl(),
                '_indieinabox' => [
                    'feed_url' => $entry->getSourceUrl(),
                    'source_network' => 'twtxt',
                ],
            ];

            $action = $this->filterService->evaluate($payload);
            if ($action === 'drop' || $action === 'mute') {
                return true;
            }
        }

        return false;
    }
    /**
     * Cleans a message by stripping Markdown formatting and collapsing it to a single line.
     *
     * @param string $text
     * @return string
     */
    public static function cleanMessage(string $text): string
    {
        // 1. Convert standard Markdown links: [Label](URL) -> Label (URL)
        $text = preg_replace_callback(
            '/\[([^\]]+)\]\(([^)]+)\)/',
            function ($matches) {
                return "{$matches[1]} ({$matches[2]})";
            },
            $text,
        );

        // 2. Convert Obsidian wikilinks with alias: [[Target|Label]] -> Label
        $text = preg_replace_callback(
            '/\[\[([^\]|]+)\|([^\]]+)\]\]/',
            function ($matches) {
                return trim($matches[2]);
            },
            $text,
        );

        // 3. Convert simple Obsidian wikilinks: [[Target]] -> Target
        $text = preg_replace_callback(
            '/\[\[([^\]]+)\]\]/',
            function ($matches) {
                return trim($matches[1]);
            },
            $text,
        );

        // 4. Remove bold/italics markers: **, *, _, `
        $text = str_replace(['**', '*', '_', '`'], '', $text);

        // 5. Replace newlines, carriage returns, and tabs with a space
        $text = str_replace(["\r", "\n", "\t"], " ", $text);

        // 6. Collapse multiple spaces
        $text = preg_replace('/\s+/', ' ', $text);

        return trim($text);
    }

    /**
     * Determines media type based on URL file extension.
     */
    public static function detectMediaType(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if ($path === null || $path === false) {
            return 'image';
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($ext) {
            'mp4', 'webm', 'ogv', 'mov' => 'video',
            'mp3', 'ogg', 'wav', 'm4a', 'flac' => 'audio',
            default => 'image',
        };
    }

    /**
     * Extracts media attachments (both markdown embeds and bare media URLs) from message.
     *
     * @param string $message
     * @return array<array{type: string, url: string, alt?: string}>
     */
    public static function extractMediaAttachments(string $message): array
    {
        $attachments = [];
        $seenUrls = [];

        // 1. Markdown image/media syntax: ![alt](url)
        if (preg_match_all('/!\[([^\]]*)\]\((https?:\/\/[^\s\)\>]+)\)/i', $message, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $alt = trim($m[1]);
                $url = htmlspecialchars_decode(trim($m[2]));
                if (!isset($seenUrls[$url])) {
                    $seenUrls[$url] = true;
                    $type = self::detectMediaType($url);
                    $attachments[] = [
                        'type' => $type,
                        'url' => $url,
                        'alt' => $alt,
                    ];
                }
            }
        }

        // 2. Bare media URLs
        $bareMediaPattern = '/\b(https?:\/\/[^\s<>"\'\)]+\.(?:png|jpe?g|gif|webp|svg|avif|mp4|webm|ogv|mov|mp3|ogg|wav|m4a|flac)(?:\?[^\s<>"\'\)]*)?(?:#[^\s<>"\'\)]*)?)/i';
        if (preg_match_all($bareMediaPattern, $message, $matches)) {
            foreach ($matches[1] as $rawUrl) {
                $url = htmlspecialchars_decode(trim($rawUrl));
                if (!isset($seenUrls[$url])) {
                    $seenUrls[$url] = true;
                    $type = self::detectMediaType($url);
                    $attachments[] = [
                        'type' => $type,
                        'url' => $url,
                        'alt' => '',
                    ];
                }
            }
        }

        return $attachments;
    }

    /**
     * Converts raw message text into HTML with Yarns markdown, subjects, mentions, hashtags, and links formatted.
     *
     * @param string $message
     * @return string
     */
    public static function formatMessageToHtml(string $message): string
    {
        // 1. Pre-process inline code blocks before HTML escaping
        $codePlaceholders = [];
        $message = preg_replace_callback('/`([^`]+)`/', function ($m) use (&$codePlaceholders) {
            $key = '___TWTXT_CODE_' . count($codePlaceholders) . '___';
            $codePlaceholders[$key] = '<code>' . htmlspecialchars($m[1], ENT_QUOTES | ENT_HTML5) . '</code>';
            return $key;
        }, $message) ?? $message;

        // Escape HTML first for security
        $html = htmlspecialchars($message, ENT_QUOTES | ENT_HTML5);

        // 2. Parse twtxt mentions: @<nick url> or escaped equivalents
        $html = preg_replace_callback(
            '/@(?:&amp;|&)?lt;([^\s&]+)\s+([^\s&]+)(?:&amp;|&)?gt;/',
            function ($matches) {
                $nick = $matches[1];
                $url = htmlspecialchars_decode($matches[2]);
                return '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '" class="mention">@' . $nick . '</a>';
            },
            $html,
        ) ?? $html;

        // 3. Parse Markdown media embeds: ![alt](url)
        $mediaPlaceholders = [];
        $html = preg_replace_callback(
            '/!\[([^\]]*)\]\((https?:\/\/[^\s\)\>]+)\)/i',
            function ($matches) use (&$mediaPlaceholders) {
                $alt = htmlspecialchars(trim($matches[1]), ENT_QUOTES | ENT_HTML5);
                $url = htmlspecialchars(htmlspecialchars_decode(trim($matches[2])), ENT_QUOTES | ENT_HTML5);
                $type = self::detectMediaType($url);

                if ($type === 'video') {
                    $tag = '<figure class="twtxt-media"><video src="' . $url . '" controls preload="metadata"></video></figure>';
                } elseif ($type === 'audio') {
                    $tag = '<figure class="twtxt-media"><audio src="' . $url . '" controls preload="metadata"></audio></figure>';
                } else {
                    $tag = '<figure class="twtxt-media"><img src="' . $url . '" alt="' . $alt . '" loading="lazy" /></figure>';
                }

                $key = '___TWTXT_MEDIA_' . count($mediaPlaceholders) . '___';
                $mediaPlaceholders[$key] = $tag;
                return $key;
            },
            $html,
        ) ?? $html;

        // 4. Parse Markdown links: [Label](https://url)
        $html = preg_replace_callback(
            '/\[([^\]]+)\]\((https?:\/\/[^\s\)\>]+)\)/i',
            function ($matches) {
                $label = $matches[1];
                $url = htmlspecialchars_decode($matches[2]);
                return '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '" target="_blank" rel="noopener">' . $label . '</a>';
            },
            $html,
        ) ?? $html;

        // 5. Parse Yarns subject tags: (#hash_or_subject)
        $subjectPlaceholders = [];
        $html = preg_replace_callback(
            '/(?<=^|\s)\(#([a-zA-Z0-9_\-\.\/]+)\)/u',
            function ($m) use (&$subjectPlaceholders) {
                $key = '___TWTXT_SUBJ_' . count($subjectPlaceholders) . '___';
                $subjectPlaceholders[$key] = '<span class="twtxt-subject">(#' . $m[1] . ')</span>';
                return $key;
            },
            $html,
        ) ?? $html;

        // 6. Parse Yarns inline markdown:
        // Bold: **text**
        $html = preg_replace('/\*\*([^*]+)\*\*/u', '<strong>$1</strong>', $html) ?? $html;

        // Italic: *text*
        $html = preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)/u', '<em>$1</em>', $html) ?? $html;

        // Strikethrough: ~~text~~
        $html = preg_replace('/~~([^~]+)~~/u', '<del>$1</del>', $html) ?? $html;

        // Blockquotes: lines starting with >
        $html = preg_replace('/(?:^|\n)&gt;\s*([^\n]+)/u', '<blockquote class="twtxt-quote">$1</blockquote>', $html) ?? $html;

        // 7. Convert raw HTTP/HTTPS URLs to links (not already part of an anchor tag)
        $html = preg_replace(
            '/(?<![="])(https?:\/\/[^\s\)\>]+)/i',
            '<a href="$1" target="_blank" rel="noopener">$1</a>',
            $html,
        ) ?? $html;

        // 8. Parse hashtags: #tag
        $html = preg_replace_callback(
            '/(?<!\w)#([a-zA-Z0-9_]+)/u',
            function ($m) {
                return '<a href="https://hub.twtxt.org/search?tag=' . $m[1] . '" class="hashtag">#' . $m[1] . '</a>';
            },
            $html,
        ) ?? $html;

        // 9. Restore placeholders (subjects, media, inline code)
        if (!empty($subjectPlaceholders)) {
            $html = strtr($html, $subjectPlaceholders);
        }
        if (!empty($mediaPlaceholders)) {
            $html = strtr($html, $mediaPlaceholders);
        }
        if (!empty($codePlaceholders)) {
            $html = strtr($html, $codePlaceholders);
        }

        return $html;
    }

    /**
     * Parses a twtxt feed string into universal Entry objects, supporting Yarns metadata and subjects.
     *
     * @param string $content
     * @param string $defaultNick
     * @param string|null $sourceUrl
     * @return Entry[]
     */
    public static function parseFeedContent(string $content, string $defaultNick, ?string $sourceUrl = null): array
    {
        $entries = [];
        $lines = explode("\n", $content);
        $feedTitle = null;
        $feedAuthor = null;
        $headerNick = $defaultNick;
        $headerUrl = $sourceUrl;

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (str_starts_with($line, '#')) {
                if (preg_match('/^#\s*([a-zA-Z0-9_-]+)\s*=\s*(.*)$/', $line, $headerMatch)) {
                    $key = strtolower(trim($headerMatch[1]));
                    $val = trim($headerMatch[2]);

                    if ($key === 'nick') {
                        $headerNick = $val;
                    } elseif ($key === 'author') {
                        $feedAuthor = $val;
                    } elseif ($key === 'title') {
                        $feedTitle = $val;
                    } elseif ($key === 'url' || $key === 'link') {
                        $headerUrl = $val;
                    }
                }
                continue;
            }

            $parts = explode("\t", $line, 2);
            if (count($parts) < 2) {
                continue;
            }

            $timestampStr = trim($parts[0]);
            $message = trim($parts[1]);

            try {
                $timestamp = new DateTimeImmutable($timestampStr);
            } catch (\Exception $e) {
                continue;
            }

            // Detect hub mentions sender info prefix e.g. "alice https://url: message"
            $nick = $feedAuthor ?? $headerNick;
            $url = $headerUrl;
            if (preg_match('/^([^\s:]+)\s+(https?:\/\/[^\s:]+):\s*(.*)$/i', $message, $matches)) {
                $nick = $matches[1];
                $url = $matches[2];
                $message = $matches[3];
            }

            // Extract Yarns subject token e.g. "(#subject)"
            $subject = null;
            if (preg_match('/(?<=^|\s)\(#([a-zA-Z0-9_\-\.\/]+)\)/u', $message, $subjMatch)) {
                $subject = $subjMatch[1];
            }

            $attachments = self::extractMediaAttachments($message);
            $html = self::formatMessageToHtml($message);
            $entries[] = Entry::fromTwtxt([
                'timestamp' => $timestamp,
                'nick' => $nick,
                'url' => $url,
                'message' => $message,
                'html' => $html,
                'title' => $subject,
                'attachments' => $attachments,
                'metadata' => [
                    'subject' => $subject,
                    'feed_title' => $feedTitle,
                    'feed_author' => $feedAuthor,
                ],
            ]);
        }

        return $entries;
    }

    /**
     * Fetches timeline updates from remote feeds.
     *
     * @param array<int, array<string, string>> $following
     * @param string $cacheDir
     * @param bool $fetchOnline If false, only reads from local cache.
     * @return Entry[]
     */
    public function fetchTimeline(array $following, string $cacheDir, bool $fetchOnline = false): array
    {
        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0777, true);
        }

        $allEntries = [];

        foreach ($following as $follow) {
            if (!isset($follow['nick']) || !isset($follow['url'])) {
                continue;
            }

            $nick = $follow['nick'];
            $url = $follow['url'];
            $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . md5($url) . '.txt';

            $feedContent = false;
            if ($fetchOnline) {
                $feedContent = self::fetchUrl($url);
            }

            if ($feedContent !== false) {
                // Save to cache
                file_put_contents($cacheFile, $feedContent);
            } elseif (is_file($cacheFile)) {
                // Read from cache
                $feedContent = file_get_contents($cacheFile);
            }

            if ($feedContent) {
                $entries = self::parseFeedContent($feedContent, $nick, $url);
                foreach ($entries as $entry) {
                    if (!$this->isEntryFiltered($entry)) {
                        $allEntries[] = $entry;
                    }
                }
            }
        }

        // Sort reverse-chronologically (newest first)
        usort($allEntries, function (Entry $a, Entry $b) {
            return $b->getPublishedAt() <=> $a->getPublishedAt();
        });

        return $allEntries;
    }

    /**
     * Queries all configured hubs to fetch replies/mentions.
     *
     * @param array<int, string> $hubs
     * @param string $fqdn
     * @param string $cacheDir
     * @param bool $fetchOnline If false, only reads from local cache.
     * @return Entry[]
     */
    public function fetchHubMentions(array $hubs, string $fqdn, string $cacheDir, bool $fetchOnline = false): array
    {
        /** @var Entry[] $allMentions */
        $allMentions = [];
        $feedUrl = rtrim($fqdn, '/') . '/twtxt.txt';

        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0777, true);
        }

        foreach ($hubs as $hub) {
            $hub = rtrim($hub, '/');
            $endpoint = "{$hub}/api/plain/mentions?url=" . urlencode($feedUrl);
            $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . 'hub_' . md5($endpoint) . '.txt';

            $content = false;
            if ($fetchOnline) {
                $content = self::fetchUrl($endpoint);
            }

            if ($content !== false) {
                // Save to cache
                file_put_contents($cacheFile, $content);
            } elseif (is_file($cacheFile)) {
                // Read from cache
                $content = file_get_contents($cacheFile);
            }

            if ($content) {
                $entries = self::parseFeedContent($content, 'hub_mention');
                foreach ($entries as $entry) {
                    if (!$this->isEntryFiltered($entry)) {
                        $allMentions[] = $entry;
                    }
                }
            }
        }

        // Deduplicate mentions by message and timestamp
        $deduped = [];
        $seen = [];
        foreach ($allMentions as $entry) {
            $key = $entry->getPublishedAt()->getTimestamp() . '_' . md5($entry->getRawContent());
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $deduped[] = $entry;
            }
        }

        // Sort reverse-chronologically (newest first)
        usort($deduped, function (Entry $a, Entry $b) {
            return $b->getPublishedAt() <=> $a->getPublishedAt();
        });

        return $deduped;
    }

    /**
     * Helper to perform high-tolerance HTTP requests.
     *
     * @param string $url
     * @return string|false
     */
    private static function fetchUrl(string $url): string|false
    {
        $options = [
            'http' => [
                'timeout' => 2.0, // Low timeout to prevent build blocking
                'header' => "User-Agent: Indieinabox/1.0 (Twtxt Fetcher)\r\n",
            ],
        ];
        $context = stream_context_create($options);
        return @file_get_contents($url, false, $context);
    }
}
