<?php

declare(strict_types=1);

namespace Modules\Quiz;

/**
 * Course catalogue backed by data/courses/<name>.json manifests and
 * data/courses/<folder>/<n>.txt lesson transcripts.
 *
 * Callers never supply file paths. A request names a course folder and a
 * sub-section title, and both are looked up in the manifests. The lesson file
 * is derived from the number in front of the title. This replaces the original
 * app's use of raw query-string values in file paths.
 */
final class Courses
{
    private string $dir;

    /** @var list<array{name:string,filename:string,folder:string,description:string,sections:list<array<string,mixed>>}>|null */
    private ?array $cache = null;

    public function __construct(?string $dir = null)
    {
        $this->dir = $dir ?? __DIR__ . '/data/courses';
    }

    /**
     * Every course manifest, in filename order.
     *
     * @return list<array{name:string,filename:string,folder:string,description:string,sections:list<array<string,mixed>>}>
     */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $list = [];
        $files = glob($this->dir . '/*.json') ?: [];
        sort($files);
        foreach ($files as $file) {
            $json = json_decode((string) file_get_contents($file), true);
            if (!is_array($json) || !isset($json['name'], $json['folder'])) {
                continue;
            }
            $list[] = [
                'name' => (string) $json['name'],
                'filename' => basename($file),
                'folder' => (string) $json['folder'],
                'description' => (string) ($json['description'] ?? ''),
                'sections' => is_array($json['sections'] ?? null) ? array_values($json['sections']) : [],
            ];
        }
        return $this->cache = $list;
    }

    /** @return array{name:string,filename:string,folder:string,description:string,sections:list<array<string,mixed>>}|null */
    public function find(string $folder): ?array
    {
        foreach ($this->all() as $course) {
            if ($course['folder'] === $folder) {
                return $course;
            }
        }
        return null;
    }

    /**
     * Resolve a lesson from a course folder and a sub-section title such as
     * "12. What Is a CPU". Returns null if either is not in the manifests.
     *
     * @return array{course:string,section:string,detail:string,file:string}|null
     */
    public function lesson(string $folder, string $detail): ?array
    {
        $course = $this->find($folder);
        if ($course === null || !preg_match('/^(\d+)\./', $detail, $m)) {
            return null;
        }
        foreach ($course['sections'] as $section) {
            foreach ($section['subSections'] ?? [] as $sub) {
                if ($sub !== $detail) {
                    continue;
                }
                $file = $this->dir . '/' . $course['folder'] . '/' . (int) $m[1] . '.txt';
                if (!is_file($file)) {
                    return null;
                }
                return [
                    'course' => $course['folder'],
                    'section' => self::sectionTitle((string) ($section['title'] ?? '')),
                    'detail' => $detail,
                    'file' => $file,
                ];
            }
        }
        return null;
    }

    /** Drop the "Book Chapter N - " prefix, as the original UI did. */
    public static function sectionTitle(string $title): string
    {
        return (string) preg_replace('/Book Chapter \d+ - /', '', $title);
    }
}
