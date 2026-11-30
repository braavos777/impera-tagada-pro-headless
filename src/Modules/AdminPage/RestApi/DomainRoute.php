<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\AdminPage\RestApi;


use ImperaTagadaProHeadless\Core\Contract\LoggerInterface;
use ImperaTagadaProHeadless\Core\ImperaMain;
use ImperaTagadaProHeadless\Core\RestApi\Action;
use ImperaTagadaProHeadless\Core\RestApi\Contract\AbstractRoute;
use ImperaTagadaProHeadless\Core\ShopConnect\ConnectionString;
use ImperaTagadaProHeadless\Core\Support\ArrayUtil;
use ImperaTagadaProHeadless\Core\Support\ShopKey;
use ImperaTagadaProHeadless\Core\Support\Utils;
use ImperaTagadaProHeadless\Modules\AdminPage\RestApi\Sanitizers\SaveDomainSanitizer;
use ImperaTagadaProHeadless\Modules\AdminPage\RestApi\Validators\DeleteDomains;
use ImperaTagadaProHeadless\Modules\AdminPage\RestApi\Validators\SaveDomain;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\Domain;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\WpDbDomainRepository;
use ImperaTagadaProHeadless\Modules\ProxyManager\DomainRotationService;
use ImperaTagadaProHeadless\Modules\ProxyManager\Enums\RotateMode;
use ImperaTagadaProHeadless\Modules\ProxyManager\RotateStrategy\RotationStrategyInterface;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use InvalidArgumentException;
use Throwable;

class DomainRoute extends AbstractRoute
{

    const BASE_URL = '/domain';

    /**
     * White-listed keys allowed for domain configuration parameters.
     */
    private const ALLOWED_DOMAIN_PARAMS = ['connection', 'time_limit', 'payment_limit', 'amount_limit'];

    public function defineActions(): array
    {
        $validator = new SaveDomain();
        $sanitizer = new SaveDomainSanitizer();

        /**
         * Sanitize first, then validate: the rules should judge the value that
         * will actually be stored, and a padded ' example.com ' is a valid
         * domain once trimmed.
         */
        return [
            Action::get(self::BASE_URL, [$this, 'get']),//Get All Domains
            Action::put(self::BASE_URL, [$this, 'create'])->useMiddlewares([$sanitizer, $validator]),//Create One Domain
            Action::post(self::BASE_URL, [$this, 'update'])->useMiddlewares([$sanitizer, $validator]),//Update One Domain
            Action::delete(self::BASE_URL, [$this, 'delete'])->middleware(new DeleteDomains())//Delete domains
        ];
    }

    public function get(WP_REST_Request $request): WP_REST_Response
    {
        /**
         * @var WpDbDomainRepository $repository
         */
        $repository = ImperaMain::resolve(WpDbDomainRepository::class);

        /**
         * @var DomainRotationService $rotationService
         */
        $rotationService = ImperaMain::resolve(DomainRotationService::class);

        /**
         * @var Domain[] $domains
         */
        $domains = $repository->findAll();

        // Never the secret: only its key id and whether one is stored.
        $serializedDomains = array_map(function (Domain $domain) {
            return $domain->toPublicArray();
        }, $domains);

        $serializedActiveDomain = null;
        $warning                = null;

        /**
         * An empty pool is a normal state for a freshly installed plugin, not a
         * server error: the settings page has to load so the first domain can
         * be added from it.
         */
        try {
            $serializedActiveDomain = $rotationService->peekCurrentDomain()?->toPublicArray();

            if ($serializedActiveDomain === null) {
                $warning = 'No active domain yet. Add a domain to start routing payments.';
            }
        } catch (Throwable $e) {
            ImperaMain::logger()->error($e);

            $warning = 'Unable to resolve the active domain. See the plugin log for details.';
        }

        return new WP_REST_Response([
            'domains' => $serializedDomains,
            'activeDomain' => $serializedActiveDomain,
            'warning' => $warning,
        ], 200);
    }

    public function create(WP_REST_Request $request): WP_REST_Response | WP_Error
    {
        $params = self::withConnection(ArrayUtil::only($request->get_params(), self::ALLOWED_DOMAIN_PARAMS), true);

        if ($params instanceof WP_Error) {
            return $params;
        }

        /**
         * @var WpDbDomainRepository $repository
         */
        $repository = ImperaMain::resolve(WpDbDomainRepository::class);

        if ($repository->findByDomain((string) ($params['domain'] ?? '')) !== null) {
            return new WP_Error(
                'domain_already_exists',
                'This domain is already in the rotation pool.',
                ['status' => 409]
            );
        }

        if ($repository->findByKeyId((string) ($params['key_id'] ?? '')) !== null) {
            return new WP_Error(
                'key_already_used',
                'This key id is already used by another domain: every proxy issues its own key.',
                ['status' => 409]
            );
        }

        $domain = Domain::fromInput($params);

        try {

            $domain->touch();

            $repository->save($domain);

            return new WP_REST_Response([
                'success' => true,
                'message' => 'Domain successfully created'
            ], 201);

        } catch (Throwable $e) {

            ImperaMain::logger()->error($e);

            return new WP_Error(
                'domain_creation_failed',
                'Failed to create domain due to database constraints.',
                ['status' => 500]
            );

        }
    }

    public function update(WP_REST_Request $request): WP_REST_Response | WP_Error
    {
        $id = (int) $request->get_param('id');

        /**
         * @var WpDbDomainRepository $repository
         */
        $repository = ImperaMain::resolve(WpDbDomainRepository::class);

        /**
         * @var RotationStrategyInterface $rotationStrategy
         */
        $rotationStrategy = ImperaMain::resolve(RotationStrategyInterface::class);

        $domain = $repository->findById($id);

        if ($domain === null) {
            return new WP_Error('domain_not_found', 'The domain entity you are trying to update does not exist.', ['status' => 404]);
        }

        // Without a connection string the domain and its key stay as they are.
        $params = self::withConnection(ArrayUtil::only($request->get_params(), self::ALLOWED_DOMAIN_PARAMS), false);

        if ($params instanceof WP_Error) {
            return $params;
        }

        $keyId  = (string) ($params['key_id'] ?? '');
        $secret = (string) ($params['secret'] ?? '');

        if ($keyId !== '') {
            $owner = $repository->findByKeyId($keyId);

            if ($owner !== null && $owner->getId() !== $domain->getId()) {
                return new WP_Error('key_already_used', 'This key id is already used by another domain: every proxy issues its own key.', ['status' => 409]);
            }

            // A new key id without its secret would pair it with the old one.
            if ($keyId !== $domain->getKeyId() && $secret === '') {
                return new WP_Error('secret_required', 'A new key id needs its secret.', ['status' => 400]);
            }
        }

        if (isset($params['domain']) && $params['domain'] !== '') {
            $owner = $repository->findByDomain((string) $params['domain']);

            if ($owner !== null && $owner->getId() !== $domain->getId()) {
                return new WP_Error('domain_already_exists', 'This domain is already in the rotation pool.', ['status' => 409]);
            }
        }

        /**
         * Only the limit the active rotation mode actually uses is editable, so
         * that is the one field the payload must carry. Every key is optional at
         * the validation layer, which is why it is checked here rather than
         * assumed: passing a missing one into a typed setter used to raise a
         * TypeError and surface as a fatal 500.
         */
        $limitParam = match ($rotationStrategy->getType()) {
            RotateMode::TIME          => 'time_limit',
            RotateMode::PAYMENT_LIMIT => 'payment_limit',
            RotateMode::AMOUNT_LIMIT  => 'amount_limit',
        };

        if (!isset($params[$limitParam])) {
            return new WP_Error(
                'domain_limit_required',
                sprintf('The "%s" parameter is required while the "%s" rotation mode is active.',
                    $limitParam,
                    $rotationStrategy->getType()->value
                ),
                ['status' => 400]
            );
        }

        try {

            match ($rotationStrategy->getType()) {
                RotateMode::TIME          => $domain->changeTimeLimit((int) $params[$limitParam]),
                RotateMode::PAYMENT_LIMIT => $domain->changePaymentLimit((int) $params[$limitParam]),
                RotateMode::AMOUNT_LIMIT  => $domain->changeAmountLimit((float) $params[$limitParam]),
            };

            /**
             * An omitted domain reaches this point as '' (the sanitizer's
             * default), and Respect's optional() lets an empty value through —
             * so an empty string means "not sent", never "clear the domain".
             */
            if (isset($params['domain']) && $params['domain'] !== '') {
                $domain->changeDomain((string) $params['domain']);
            }

            // Taken out of the rotation, the domain keeps its key: orders
            // paid through it still get their pushes and status checks.
            $isActive = $request->get_param('is_active');

            if ($isActive !== null) {
                $isActive = Utils::parseBool($isActive, true);

                if (!$isActive && $domain->getIsActive()) {
                    $domain->block('Blocked by an administrator.');
                } elseif ($isActive && !$domain->getIsActive()) {
                    $domain->unblock();
                }
            }

            // Empty secret: the stored one stays.
            if ($keyId !== '' || $secret !== '') {
                $domain->changeKey($keyId !== '' ? $keyId : (string) $domain->getKeyId(), $secret);
            }

            $repository->save($domain);

            return new WP_REST_Response([
                'success' => true,
                'message' => 'Domain successfully updated'
            ], 200);

        } catch (Throwable $e) {
            ImperaMain::logger()->error($e);

            return new WP_Error('domain_update_failed', 'Failed to update domain.', ['status' => 500]);
        }
    }

    /**
     * Endpoint: DELETE /domain
     * Handles safe bulk domain drops delegated strictly to the Domain Repository layer.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function delete(WP_REST_Request $request): WP_REST_Response|WP_Error
    {

        $ids = $request->get_param('ids');


        try {
            /**
             * @var WpDbDomainRepository $repository
             */
            $repository = ImperaMain::resolve(WpDbDomainRepository::class);

            $deletedCount = $repository->deleteByIds((array) $ids);

            if ($deletedCount === 0) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => 'No domain records found matching the provided identifiers.'
                ], 404);
            }

            return new WP_REST_Response([
                'success'       => true,
                'deleted_count' => $deletedCount,
                'message'       => sprintf('Successfully purged %d domains from the routing matrix.', $deletedCount)
            ], 200);

        } catch (Throwable $e) {
            ImperaMain::logger()->error($e);

            return new WP_Error(
                'domain_deletion_failed',
                'An infrastructure error occurred while trying to batch delete domains.',
                ['status' => 500]
            );
        }
    }

    /**
     * Keys are used as-is: only trimmed, never run through a text sanitizer
     * that could silently drop characters from a secret.
     */
    /**
     * The proxy domain, its key id and secret come only from a connection
     * string issued for this shop and this gateway (contract v1, 3.2).
     */
    private static function withConnection(array $params, bool $required): array|WP_Error
    {
        $raw = is_scalar($params['connection'] ?? null) ? trim((string) $params['connection']) : '';

        unset($params['connection'], $params['domain'], $params['key_id'], $params['secret']);

        if ($raw === '') {
            return $required
                ? new WP_Error('connection_required', 'Paste the connection string issued for this shop on the proxy.', ['status' => 400])
                : $params;
        }

        try {
            $connection = ConnectionString::parse($raw, ShopKey::GATEWAY);
        } catch (InvalidArgumentException $e) {
            return new WP_Error('connection_invalid', ConnectionString::message($e->getMessage()), ['status' => 400]);
        }

        $params['domain'] = $connection->host;
        $params['key_id'] = $connection->keyId;
        $params['secret'] = $connection->secret;

        return $params;
    }

    public function permissionCallback(WP_REST_Request $request): bool
    {
        return current_user_can('manage_options');
    }
}
