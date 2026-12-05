<?php
declare(strict_types=1);

namespace Pratyangi\Catalog;

use Pratyangi\Auth\Validator;
use Pratyangi\Http\Context;
use Pratyangi\Http\Request;
use Pratyangi\Http\Response;

/** GET /catalog/products (public, read-only). */
final class CatalogController
{
    public function __construct(private CatalogService $service)
    {
    }

    public function products(Request $request, Context $context): Response
    {
        $result = $this->service->list(Validator::catalogQuery($request->query));
        // STORE16: the API answer keeps exactly the 12 contract keys; the extra page-only keys (images, description, ...) stay on the server
        $result['page']['products'] = array_map(static fn (array $p): array => array_intersect_key($p, array_flip(CatalogMapper::CONTRACT_KEYS))
            // SF1: the bag needs each colour's stock; only products with colours get the extra key, so old answers are unchanged
            + (($p['colours'] ?? []) !== [] ? ['colours' => array_map(static fn (array $c): array => ['id' => $c['id'], 'name' => $c['name'], 'hex' => $c['hex'], 'available' => min($c['available'], CatalogMapper::MAX_REPORTED_QUANTITY)], $p['colours'])] : []),$result['page']['products']);
        // a browser may keep the answer only for what is left of our own cache time; old or uncached data is never stored
        return Response::json($result['page'])->setHeader('Cache-Control', $result['maxAge'] > 0 ? 'public, max-age=' . $result['maxAge'] : 'no-store');
    }
}
