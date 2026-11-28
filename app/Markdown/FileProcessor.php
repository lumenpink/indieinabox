<?php

declare(strict_types=1);

namespace Indieinabox\Markdown;

/**
 * Class FileProcessor
 */
class FileProcessor
{
    /**
     * @var \Indieinabox\Site\Site
     */
    private $site;

    /**
     * @var string
     */
    private $base;

    /**
     * @param \Indieinabox\Site\Site $site
     * @param string $base
     */
    public function __construct(\Indieinabox\Site\Site $site, string $base)
    {
        $this->site = $site;
        $this->base = $base;
    }

    /**
     * @param  string $file
     * @return bool
     */
    public function isValidFile(string $file): bool
    {
        if (!file_exists($file) || !is_readable($file)) {
            return false;
        }

        $ext = pathinfo($file, PATHINFO_EXTENSION);
        return in_array($ext, $this->site->support->support, true);
    }

    /**
     * @param  string $file
     * @return array{ext: string, filename: string}
     */
    public function getFileInfo(string $file): array
    {
        return [
            'ext' => pathinfo($file, PATHINFO_EXTENSION),
            'filename' => pathinfo($file, PATHINFO_FILENAME),
        ];
    }

    /**
     * @param  string $file
     * @return string
     */
    public function generateBaseSlug(string $file): string
    {
        $contentPath = rtrim($this->site->paths->getContentPath(), DIRECTORY_SEPARATOR);
        $slug = str_replace($contentPath, "", $file);
        $slug = ltrim($slug, DIRECTORY_SEPARATOR);
        $contentDirRegex = preg_quote(trim(basename($contentPath), DIRECTORY_SEPARATOR), '/');
        return ltrim((string) preg_replace("/^" . $contentDirRegex . "/", "", $slug), DIRECTORY_SEPARATOR);
    }

    /**
     * @param  array<string, mixed> $page
     * @return string
     */
    public function determineLayout(array $page): string
    {
        $layout = "page";

        if (isset($page["layout"])) {
            $layoutFile = $this->base . DIRECTORY_SEPARATOR . "resources"
                . DIRECTORY_SEPARATOR . "views"
                . DIRECTORY_SEPARATOR . $page["layout"] . ".php";
            if (file_exists($layoutFile) && is_readable($layoutFile)) {
                return $page["layout"];
            }
        }

        $slugParts = explode("/", trim($page["slug"], "/"));
        if (count($slugParts) > 1) {
            $folderName = trim($slugParts[count($slugParts) - 2]);
            $layoutFile = $this->base . DIRECTORY_SEPARATOR . "resources"
                . DIRECTORY_SEPARATOR . "views"
                . DIRECTORY_SEPARATOR . $folderName . ".php";
            if (file_exists($layoutFile) && is_readable($layoutFile)) {
                return $folderName;
            }
        }

        return $layout;
    }
}
