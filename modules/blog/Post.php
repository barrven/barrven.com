<?php

declare(strict_types=1);

namespace Modules\Blog;

use Core\Markdown;

/** One blog post: front-matter fields plus the Markdown body. */
final class Post
{
    /** @var list<array{level:int,id:string,text:string}> */
    private array $headings = [];
    private ?string $html = null;

    /** @param list<string> $tags */
    public function __construct(
        public readonly string $slug,
        public readonly string $title,
        public readonly \DateTimeImmutable $date,
        public readonly string $summary,
        public readonly array $tags,
        public readonly bool $draft,
        public readonly string $markdown,
        public readonly ?\DateTimeImmutable $updated = null,
    ) {
    }

    /** The body rendered to HTML (cached on the object). */
    public function html(): string
    {
        if ($this->html === null) {
            $md = new Markdown();
            $this->html = $md->convert($this->markdown);
            $this->headings = $md->headings();
        }

        return $this->html;
    }

    /** h2/h3 headings, for a table of contents. @return list<array{level:int,id:string,text:string}> */
    public function headings(): array
    {
        $this->html();

        return $this->headings;
    }

    public function readingMinutes(): int
    {
        $words = str_word_count(Markdown::plainText($this->markdown));

        return max(1, (int) ceil($words / 220));
    }

    public function url(): string
    {
        return '/blog/' . $this->slug;
    }
}
