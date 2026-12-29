<?php

namespace Tests\Concerns;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Services\ArticleSourceService;
use Illuminate\Support\Arr;

/**
 * 測試裡的一篇文章，不管它存成作品還是文件都用同一組欄位讀寫（`StoresArticlesEitherWay`）。
 *
 * 欄位名稱用文件的那一套；存成作品時 `status` 換成 `is_visible`，內文、日期與來源欄位讀寫 `article_contents`。
 *
 * @property-read int $id
 * @property-read string $title
 * @property-read string $body
 * @property-read int $status
 */
final class StoredArticle
{
    public function __construct(public Documentation|Implementation $row) {}

    public function __get(string $name): mixed
    {
        return match (true) {
            $name === 'id', $name === 'title' => $this->row->{$name},
            $name === 'status' => $this->row->isPublished() ? Documentation::STATUS_PUBLISHED : Documentation::STATUS_DRAFT,
            default => $this->row->articleFields()->{$name},
        };
    }

    /** @param  array<string, mixed>  $attributes */
    public function forceFill(array $attributes): self
    {
        if ($this->row instanceof Implementation && array_key_exists('status', $attributes)) {
            $attributes['is_visible'] = $attributes['status'] === Documentation::STATUS_PUBLISHED;
            unset($attributes['status']);
        }
        $own = $this->row instanceof Implementation ? ['title', 'is_visible'] : array_keys($attributes);
        $this->row->forceFill(Arr::only($attributes, $own));
        $this->row->articleFields()->forceFill(Arr::except($attributes, $own));

        return $this;
    }

    public function save(): void
    {
        $this->row->articleFields()->save();
        $this->row->save();
    }

    public function refresh(): self
    {
        $this->row->refresh();

        return $this;
    }

    /**
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    public function only(array $names): array
    {
        return array_combine($names, array_map(fn (string $name) => $this->{$name}, $names));
    }

    public function contentHash(): string
    {
        return ArticleSourceService::importedContentHash($this->row);
    }

    /** 已經從某個來源檔案匯入過、之後站上沒改過。 */
    public function importedFrom(string $repo, string $key, string $path, string $blobSha, ?string $commitSha = null): self
    {
        $this->forceFill([
            'source_repo' => $repo, 'source_key' => $key, 'source_path' => $path,
            'source_blob_sha' => $blobSha, 'source_commit_sha' => $commitSha, 'source_body_hash' => $this->contentHash(),
        ])->save();

        return $this;
    }
}
