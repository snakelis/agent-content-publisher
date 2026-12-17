<?php

namespace App\Console\Commands\Business;

use App\Models\Business\Account;
use App\Models\Business\Article;
use App\Models\Business\Execution;
use App\Models\Business\Metric;
use App\Services\Business\ArticleService;
use App\Services\Business\ExecutionService;
use App\Services\Business\ManuscriptService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class ImportPublisherHistory extends Command
{
    protected $signature = 'publisher:import-history {--file= : 受信任的离线迁移包 JSON} {--apply : 校验后实际导入；默认仅核对}';

    protected $description = '核对或导入账号、已发表事实、原稿、指标和删除排除依据，不迁入旧任务或进行中流程';

    public function handle(ExecutionService $execution, ManuscriptService $manuscripts, ArticleService $articles): int
    {
        if (! is_string($this->option('file')) || ! is_file($this->option('file'))) {
            $this->error('请提供本地离线迁移包。');

            return self::FAILURE;
        }
        $file = realpath($this->option('file'));
        $paths = (object) ['paths' => []];
        try {
            if (filesize($file) > 32 * 1024 * 1024) {
                throw new \RuntimeException('迁移包过大。');
            }
            $bundle = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            Validator::make($bundle, [
                'format' => ['required', 'in:publisher-migration-1'], 'accounts' => ['required', 'array'],
                'accounts.*.name' => ['required', 'string', 'max:255'], 'accounts.*.platform_identifier' => ['required', 'string', 'distinct', 'max:255'],
                'articles' => ['present', 'array'], 'articles.*.account_identifier' => ['required', 'string'],
                'articles.*.title' => ['required', 'string', 'max:255'], 'articles.*.article_id' => ['required', 'string', 'max:128'],
                'articles.*.body_url' => ['required', 'url:https', 'max:1024'], 'articles.*.published_at' => ['sometimes', 'date'],
                'articles.*.published_date' => ['required', 'date_format:Y-m-d'], 'articles.*.deleted_at' => ['sometimes', 'nullable', 'date'],
            ])->validate();
            $declared = array_column($bundle['accounts'], null, 'platform_identifier');
            $seen = [];
            foreach ($bundle['articles'] as $row) {
                if (! isset($declared[$row['account_identifier']])) {
                    throw new \RuntimeException('文章的公众号不在本包账号清单中。');
                }
                $key = $row['account_identifier'].':'.$execution->publicationKey($row['body_url']);
                if (isset($seen[$key])) {
                    throw new \RuntimeException('同一包中存在重复平台文章身份。');
                }
                $seen[$key] = true;
                foreach ($row['assets'] ?? [] as $kind => $asset) {
                    if (! in_array($kind, ['word', 'cover'], true)) {
                        throw new \RuntimeException('原稿附件类型无效。');
                    }
                    $this->asset(dirname($file), $asset);
                }
                foreach ($row['metrics'] ?? [] as $metric) {
                    Validator::make($metric, ['collected_at' => ['required', 'date'], 'data.values' => ['required', 'array'], 'data.period_label' => ['required', 'string'], 'data.source' => ['required', 'in:wechat_backend'], 'missing' => ['present', 'array']])->validate();
                    foreach ($metric['data']['values'] as $value) {
                        if ($value !== null && (! is_int($value) || $value < 0)) {
                            throw new \RuntimeException('指标必须保留原始非负整数或缺值。');
                        }
                    }
                }
            }
            $stats = ['accounts' => count($bundle['accounts']), 'articles' => count($bundle['articles']), 'deleted' => count(array_filter($bundle['articles'], fn ($r) => ! empty($r['deleted_at']))), 'created' => 0, 'existing' => 0];
            if (! $this->option('apply')) {
                $this->line(json_encode(['mode' => 'dry-run', ...$stats], JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }
            DB::transaction(function () use ($bundle, $file, $paths, $execution, $manuscripts, $articles, &$stats) {
                $accounts = [];
                foreach ($bundle['accounts'] as $row) {
                    $defaults = ArticleService::options(['target' => 'draft', 'wait_minutes' => 15], $row['defaults'] ?? []);
                    $accounts[$row['platform_identifier']] = Account::firstOrCreate(['platform_identifier' => $row['platform_identifier']], ['name' => $row['name'], 'instructions' => $row['instructions'] ?? '', 'defaults' => $defaults]);
                }
                foreach ($bundle['articles'] as $row) {
                    $account = $accounts[$row['account_identifier']];
                    Account::whereKey($account->id)->lockForUpdate()->firstOrFail();
                    $key = $execution->publicationKey($row['body_url']);
                    $matches = Article::withTrashed()->where('account_id', $account->id)->where(fn ($q) => $q->where('publication_key', $key)->orWhere('platform_article_id', $row['article_id']))->get();
                    if ($matches->count() > 1) {
                        throw new \RuntimeException('平台身份和正文链接对应不同记录，停止迁移。');
                    }
                    if ($matches->isNotEmpty()) {
                        $stats['existing']++;

                        continue;
                    }
                    $r = Request::create('/', 'POST');
                    $r->attributes->set('publisher_files', $paths);
                    foreach ($row['assets'] ?? [] as $kind => $asset) {
                        $r->files->set($kind, new UploadedFile($this->asset(dirname($file), $asset), $asset['name'], test: true));
                    }
                    [$assets, $preview] = $manuscripts->prepare($r, $account->id);
                    $a = Article::create(['account_id' => $account->id, 'title' => $row['title'], 'source' => 'history', 'actor' => 'system:migration', 'settings' => ['target' => 'publish', 'wait_minutes' => 0],
                        'state' => 'published', 'assets' => $assets ?: null, 'preview' => $preview, 'platform_article_id' => $row['article_id'], 'body_url' => $row['body_url'], 'publication_key' => $key,
                        'published_at' => isset($row['published_at']) ? Carbon::parse($row['published_at'])->utc() : null, 'published_date' => $row['published_date'], 'time_precision' => isset($row['published_at']) ? 'exact' : 'date',
                        'deleted_at' => isset($row['deleted_at']) ? Carbon::parse($row['deleted_at'])->utc() : null]);
                    $articles->event($a, '离线导入已发表事实，未创建旧流程或补造生产节点。', ['source' => 'publisher-migration-1']);
                    if (! empty($row['metrics'])) {
                        $audit = Execution::create(['account_id' => $account->id, 'article_id' => $a->id, 'kind' => 'history', 'status' => 'succeeded', 'phase' => 'confirmed', 'input' => ['parameters' => ['source' => 'offline_migration']], 'available_at' => now(), 'result' => ['source' => 'offline_migration']]);
                        foreach ($row['metrics'] as $i => $metric) {
                            Metric::create(['account_id' => $account->id, 'article_id' => $a->id, 'execution_id' => $audit->id, 'target_key' => 'import:'.$i, 'collected_at' => Carbon::parse($metric['collected_at'])->utc(), 'data' => $metric['data'], 'missing' => $metric['missing']]);
                        }
                    }
                    $stats['created']++;
                }
            });
            $this->line(json_encode(['mode' => 'applied', ...$stats], JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $manuscripts->discard(array_map(fn ($p) => ['path' => $p], $paths->paths));
            $this->error('迁移未完成：'.($e instanceof ValidationException ? '迁移包字段或文件不符合约定。' : ($e instanceof \RuntimeException && ! $e instanceof QueryException ? $e->getMessage() : '请检查迁移包和独立数据库。')));

            return self::FAILURE;
        }
    }

    private function asset(string $base, array $asset): string
    {
        $path = realpath($base.'/'.($asset['relative_path'] ?? ''));
        if (! $path || ! str_starts_with($path, $base.DIRECTORY_SEPARATOR) || ! is_file($path) || ! isset($asset['name'], $asset['sha256']) || ! hash_equals($asset['sha256'], hash_file('sha256', $path))) {
            throw new \RuntimeException('原稿附件不在迁移包内或指纹不符。');
        }

        return $path;
    }
}
