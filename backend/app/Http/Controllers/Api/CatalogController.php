<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Meilisearch\Client as MeilisearchClient;

class CatalogController extends Controller
{
    public function index(Request $request, MeilisearchClient $meili): JsonResponse
    {
        $perPage = max(1, min(48, (int) $request->input('per_page', 24)));
        $page = max(1, (int) $request->input('page', 1));

        if (config('scout.driver') === 'meilisearch') {
            $categoriesBySlug = $this->categoriesBySlug();
            $filters = [];

            if ($request->filled('category')) {
                $slug = $request->string('category')->toString();
                if (! isset($categoriesBySlug[$slug])) {
                    return response()->json(['data' => [], 'facets' => [], 'total' => 0, 'last_page' => 1]);
                }
                $filters[] = 'category = '.json_encode($slug, JSON_THROW_ON_ERROR);
            }

            if ($request->filled('maker')) {
                $filters[] = 'maker = '.json_encode($request->string('maker')->toString(), JSON_THROW_ON_ERROR);
            }

            if ($request->filled('min_price')) {
                $filters[] = 'price_centimes >= '.max(0, (int) $request->input('min_price'));
            }

            if ($request->filled('max_price')) {
                $filters[] = 'price_centimes <= '.max(0, (int) $request->input('max_price'));
            }

            $options = [
                'facets' => ['category', 'maker'],
                'hitsPerPage' => $perPage,
                'page' => $page,
            ];

            if ($filters !== []) {
                $options['filter'] = implode(' AND ', $filters);
            }

            $sort = $request->string('sort')->toString();
            if ($sort === 'price_asc') {
                $options['sort'] = ['price_centimes:asc'];
            } elseif ($sort === 'price_desc') {
                $options['sort'] = ['price_centimes:desc'];
            } elseif ($sort === 'newest') {
                $options['sort'] = ['created_at_ts:desc'];
            }

            $indexName = config('scout.prefix').'variants';
            $search = $meili->index($indexName)->search($request->string('q')->toString(), $options)->toArray();
            $hits = $search['hits'] ?? [];
            $ids = array_column($hits, 'id');

            $ordered = collect();
            if ($ids !== []) {
                $liveVariants = DB::table('variants')
                    ->join('products', 'variants.product_id', '=', 'products.id')
                    ->whereIn('variants.id', $ids)
                    ->where('products.active', true)
                    ->select('variants.id', 'variants.stock_physical', 'variants.stock_reserved', 'products.image')
                    ->get()
                    ->keyBy('id');

                foreach ($hits as $hit) {
                    $id = $hit['id'] ?? null;
                    $live = $id !== null ? $liveVariants->get($id) : null;
                    if (! $live) {
                        continue;
                    }
                    $catSlug = (string) ($hit['category'] ?? '');
                    $ordered->push((object) [
                        'id' => (int) $id,
                        'name' => $hit['name'] ?? '',
                        'description' => $hit['description'] ?? '',
                        'image' => $live->image ?? ($hit['image'] ?? null),
                        'sku' => $hit['sku'] ?? '',
                        'price_centimes' => (int) ($hit['price_centimes'] ?? 0),
                        'stock_physical' => (int) $live->stock_physical,
                        'stock_reserved' => (int) $live->stock_reserved,
                        'category' => $hit['category_name'] ?? ($categoriesBySlug[$catSlug] ?? $catSlug),
                        'maker' => $hit['maker'] ?? '',
                    ]);
                }
            }

            $totalHits = (int) ($search['totalHits'] ?? $ordered->count());
            $paginator = new LengthAwarePaginator($ordered, $totalHits, $perPage, $page, [
                'path' => $request->url(),
                'query' => $request->query(),
            ]);

            return response()->json($paginator->toArray() + ['facets' => $search['facetDistribution'] ?? []]);
        }

        $query = DB::table('products')
            ->join('variants', 'products.id', '=', 'variants.product_id')
            ->join('categories', 'products.category_id', '=', 'categories.id')
            ->join('seller_profiles', 'products.seller_id', '=', 'seller_profiles.user_id')
            ->where('products.active', true)
            ->where('seller_profiles.status', 'approved');

        if ($request->filled('q')) {
            $q = '%'.$request->string('q')->toString().'%';
            $query->where(function ($sub) use ($q): void {
                $sub->where('products.name', 'like', $q)
                    ->orWhere('products.description', 'like', $q)
                    ->orWhere('seller_profiles.shop_name', 'like', $q);
            });
        }
        if ($request->filled('category')) {
            $query->where('categories.slug', $request->string('category')->toString());
        }
        if ($request->filled('maker')) {
            $query->where('seller_profiles.shop_name', $request->string('maker')->toString());
        }
        if ($request->filled('min_price')) {
            $query->where('variants.price_centimes', '>=', max(0, (int) $request->input('min_price')));
        }
        if ($request->filled('max_price')) {
            $query->where('variants.price_centimes', '<=', max(0, (int) $request->input('max_price')));
        }

        $sort = $request->string('sort')->toString();
        if ($sort === 'price_asc') {
            $query->orderBy('variants.price_centimes');
        } elseif ($sort === 'price_desc') {
            $query->orderByDesc('variants.price_centimes');
        } elseif ($sort === 'newest') {
            $query->orderByDesc('products.id');
        } else {
            $query->orderBy('products.id');
        }

        return response()->json(
            $query->select(
                'variants.id',
                'products.name',
                'products.description',
                'products.image',
                'variants.sku',
                'variants.price_centimes',
                'variants.stock_physical',
                'variants.stock_reserved',
                'categories.name as category',
                'seller_profiles.shop_name as maker'
            )->paginate($perPage)
        );
    }

    public function suggest(Request $request, MeilisearchClient $meili): JsonResponse
    {
        $q = trim($request->string('q')->toString());
        if ($q === '') {
            return response()->json(['suggestions' => []]);
        }

        if (config('scout.driver') === 'meilisearch') {
            $indexName = config('scout.prefix').'variants';
            $search = $meili->index($indexName)->search($q, [
                'limit' => 8,
                'attributesToRetrieve' => ['id', 'name', 'category', 'maker', 'price_centimes'],
            ])->toArray();

            return response()->json(['suggestions' => $search['hits'] ?? []]);
        }

        $like = '%'.$q.'%';
        $rows = DB::table('variants')
            ->join('products', 'variants.product_id', '=', 'products.id')
            ->join('categories', 'products.category_id', '=', 'categories.id')
            ->join('seller_profiles', 'products.seller_id', '=', 'seller_profiles.user_id')
            ->where('products.active', true)
            ->where('seller_profiles.status', 'approved')
            ->where(function ($sub) use ($like): void {
                $sub->where('products.name', 'like', $like)
                    ->orWhere('seller_profiles.shop_name', 'like', $like);
            })
            ->limit(8)
            ->select('variants.id', 'products.name', 'categories.slug as category', 'seller_profiles.shop_name as maker', 'variants.price_centimes')
            ->get();

        return response()->json(['suggestions' => $rows]);
    }

    public function detail(int $variantId): JsonResponse
    {
        $product = DB::table('variants')->join('products', 'variants.product_id', '=', 'products.id')
            ->join('categories', 'products.category_id', '=', 'categories.id')
            ->join('seller_profiles', 'products.seller_id', '=', 'seller_profiles.user_id')
            ->where('variants.id', $variantId)->where('products.active', true)->where('seller_profiles.status', 'approved')
            ->select('variants.id', 'products.name', 'products.description', 'products.image', 'variants.sku', 'variants.price_centimes',
                'variants.stock_physical', 'variants.stock_reserved', 'categories.name as category', 'seller_profiles.shop_name as maker')->first();
        abort_unless($product, 404);

        return response()->json($product);
    }

    public function categories(): JsonResponse
    {
        return response()->json(Cache::remember('catalog:categories_list', 300, fn () => DB::table('categories')->orderBy('name')->get()->all()));
    }

    /** @return array<string,string> */
    private function categoriesBySlug(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $cached = Cache::remember('catalog:categories_by_slug', 300, function (): array {
            return DB::table('categories')->pluck('name', 'slug')->all();
        });

        return $cached;
    }
}
