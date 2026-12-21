<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CatalogReportImportResource;
use App\Http\Resources\CatalogRevenueLineResource;
use App\Http\Resources\CatalogRevenueShareResource;
use App\Models\CatalogRelease;
use App\Models\User;
use App\Services\Catalog\Revenue\RevenueImportService;
use App\Services\Catalog\Revenue\RevenueShareService;
use App\Traits\ApiResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminCatalogRevenueController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly RevenueImportService $imports, private readonly RevenueShareService $shares) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'in:previewed,posted,superseded,discarded'],
            'accounted_month' => ['sometimes', 'date_format:Y-m'],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $page = $this->imports->list($filters);

        return $this->paginated('Report imports retrieved.', CatalogReportImportResource::collection($page), $page);
    }

    public function upload(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'extensions:xlsx', 'max:'.config('catalog.revenue.max_file_kb')],
            'accounted_month' => ['required', 'date_format:Y-m'],
        ]);
        $import = $this->imports->upload(auth('api')->id(), $request->file('file'), $data['accounted_month']);

        return $this->created('Report imported for preview.', $this->preview($import->id));
    }

    public function show(string $import): JsonResponse
    {
        return $this->success('Report import retrieved.', $this->preview($import));
    }

    public function update(Request $request, string $import): JsonResponse
    {
        $data = $request->validate(['summary_net' => ['required', 'string', 'regex:/\A-?\d{1,10}(\.\d{1,10})?\z/']]);
        $this->imports->setSummaryNet($import, $data['summary_net']);

        return $this->success('Summary Net saved.', $this->preview($import));
    }

    public function destroy(string $import): JsonResponse
    {
        $this->imports->discard($import);

        return $this->success('Report import discarded.');
    }

    public function lines(Request $request, string $import): JsonResponse
    {
        $data = $request->validate([
            'filter' => ['sometimes', 'in:unmatched,matched,ignored'],
            'limit' => ['sometimes', 'integer', 'between:1,200'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $page = $this->imports->lines($import, $data['filter'] ?? null, (int) ($data['limit'] ?? 50));

        return $this->paginated('Report rows retrieved.', CatalogRevenueLineResource::collection($page), $page);
    }

    public function mapLine(Request $request, string $import, int $line): JsonResponse
    {
        $data = $request->validate([
            'ignore' => ['sometimes', 'boolean'],
            'release_id' => ['required_unless:ignore,true', 'nullable', 'uuid'],
            'track_id' => ['sometimes', 'nullable', 'uuid'],
            'apply_to_similar' => ['sometimes', 'boolean'],
        ]);
        $result = $this->imports->mapLine($import, $line, $data['release_id'] ?? null, $data['track_id'] ?? null, $request->boolean('ignore'), $request->boolean('apply_to_similar', false));

        return $this->success('Report row updated.', [
            'line' => new CatalogRevenueLineResource($result['line']),
            'also_updated' => $result['also_updated'],
            'import' => $this->preview($import),
        ]);
    }

    public function post(string $import): JsonResponse
    {
        $this->imports->post($import, auth('api')->id());

        return $this->success('Report posted to the ledger.', $this->preview($import));
    }

    public function shares(): JsonResponse
    {
        $overview = $this->shares->overview();
        // Names are only for reading the list; the override itself stays keyed by id.
        $owners = User::whereKey(array_column($overview['accounts'], 'scope_id'))->get()->keyBy('id');
        $titles = CatalogRelease::whereKey(array_column($overview['releases'], 'scope_id'))->pluck('title', 'id');
        foreach ($overview['accounts'] as $share) {
            $owner = $owners->get((int) $share->scope_id);
            $share->setAttribute('label', $owner ? $owner->name.' · '.$owner->email : null);
        }
        foreach ($overview['releases'] as $share) {
            $share->setAttribute('label', $titles->get($share->scope_id));
        }

        return $this->success('Revenue shares retrieved.', [
            'default' => $overview['default'] ? new CatalogRevenueShareResource($overview['default']) : null,
            'accounts' => CatalogRevenueShareResource::collection($overview['accounts']),
            'releases' => CatalogRevenueShareResource::collection($overview['releases']),
        ]);
    }

    /** Accounts that own a release, found by name or email, to set an override for. */
    public function accounts(Request $request): JsonResponse
    {
        $search = $request->validate(['search' => ['required', 'string', 'max:255']])['search'];
        // '!' escapes the wildcards the same way on every supported database.
        $term = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $accounts = User::whereIn('id', CatalogRelease::query()->select('user_id'))
            ->where(fn ($query) => $query->whereRaw("lower(name) like ? escape '!'", [$term])->orWhereRaw("lower(email) like ? escape '!'", [$term]))
            ->orderBy('name')->limit(20)->get();

        return $this->success('Accounts retrieved.', $accounts->map->only(['id', 'name', 'email'])->all());
    }

    public function setDefaultShare(Request $request): JsonResponse
    {
        return $this->saveShare($request, 'default', '*');
    }

    public function setAccountShare(Request $request, int $owner): JsonResponse
    {
        abort_unless(User::whereKey($owner)->exists(), 404);

        return $this->saveShare($request, 'account', (string) $owner);
    }

    public function setReleaseShare(Request $request, string $release): JsonResponse
    {
        abort_unless(CatalogRelease::whereKey($release)->exists(), 404);

        return $this->saveShare($request, 'release', $release);
    }

    public function clearAccountShare(int $owner): JsonResponse
    {
        $this->shares->clear('account', (string) $owner);

        return $this->success('Account override removed.');
    }

    public function clearReleaseShare(string $release): JsonResponse
    {
        $this->shares->clear('release', $release);

        return $this->success('Release override removed.');
    }

    private function saveShare(Request $request, string $scope, string $scopeId): JsonResponse
    {
        $data = $request->validate(['share_pct' => ['required', function (string $attribute, mixed $value, Closure $fail): void {
            $text = is_int($value) || is_float($value) ? json_encode($value) : $value;
            if (! is_string($text) || ! preg_match('/\A(?:100(?:\.0{1,2})?|\d{1,2}(?:\.\d{1,2})?)\z/', $text)) {
                $fail('The share must be a percentage from 0 to 100 with at most 2 decimals.');
            }
        }]]);
        $value = $data['share_pct'];

        return $this->success('Revenue share saved.', new CatalogRevenueShareResource($this->shares->set($scope, $scopeId, is_string($value) ? $value : json_encode($value), auth('api')->id())));
    }

    private function preview(string $id): CatalogReportImportResource
    {
        $import = $this->imports->find($id);

        return (new CatalogReportImportResource($import))->withBlockers($import->status === 'previewed' ? $this->imports->blockers($import) : null);
    }
}
