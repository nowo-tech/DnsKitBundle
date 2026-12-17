<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Controller;

use Nowo\DnsKitBundle\Application\DnsConnectionServiceInterface;
use Nowo\DnsKitBundle\Application\DnsKitGuard;
use Nowo\DnsKitBundle\Application\DnsSnapshotReader;
use Nowo\DnsKitBundle\Application\DnsSnapshotReaderInterface;
use Nowo\DnsKitBundle\Application\DnsSnapshotRefresherInterface;
use Nowo\DnsKitBundle\Domain\Dto\ConnectionView;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\PageRequest;
use Nowo\DnsKitBundle\Domain\Dto\RecordFilter;
use Nowo\DnsKitBundle\Domain\Dto\RefreshStateView;
use Nowo\DnsKitBundle\Domain\Dto\TokenCheck;
use Nowo\DnsKitBundle\Domain\Dto\ZoneFilter;
use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\ZoneStatus;
use Nowo\DnsKitBundle\Domain\Exception\DnsAccessDeniedException;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Port\DnsActorResolverInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsKitSettingsProviderInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsTenantResolverInterface;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\ZoneSnapshotId;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Form\ConnectionType;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Form\RecordFilterType;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Form\ZoneFilterType;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Ui\DnsKitPages;
use Nowo\TransactionContract\ConcurrencyConflict;
use Psr\Clock\ClockInterface;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

use function array_filter;
use function array_flip;
use function in_array;
use function is_numeric;
use function is_string;
use function min;
use function preg_match;

/**
 * The optional pages (contract section 16, Q-DNS-12; `ui.enabled` and the routes imported): connections (add with
 * *Test connection*, relabel, replace the token, remove, check again, refresh), the zone list and a zone with its
 * records, all read from the snapshot (no provider call on page load), plus the refresh state of each connection.
 *
 * Access (REQ-UI-002): no signed-in user ⇒ the firewall's login / 401; the tenant gate off ⇒ 403 "not included"; a
 * refused permission ⇒ 403; a foreign or unknown id, or a connection / zone the person may not view ⇒ 404. Every
 * POST is a Symfony form with its CSRF token (REQ-SEC-005). The services run the guard again (deny by default).
 * *Refresh* only records a request and answers 202 (Q-DNS-9); provider calls (add, replace, check, test) run outside
 * any transaction. Stateless (worker mode).
 */
final readonly class DnsKitController
{
    /** The notices a redirect may carry (`?notice=`). */
    private const NOTICES = ['added', 'relabelled', 'token_replaced', 'removed', 'checked'];

    /**
     * Wires the collaborators.
     */
    public function __construct(
        private DnsConnectionServiceInterface $connections,
        private DnsSnapshotReaderInterface $reader,
        private DnsSnapshotRefresherInterface $refresher,
        private DnsKitGuard $guard,
        private DnsTenantResolverInterface $tenants,
        private DnsActorResolverInterface $actors,
        private DnsKitSettingsProviderInterface $settings,
        private Environment $twig,
        private FormFactoryInterface $forms,
        private UrlGeneratorInterface $urls,
        private DnsKitPages $pages,
        private ClockInterface $clock,
        private ?TranslatorInterface $translator = null,
        private bool $allowUnauthenticated = false,
    ) {
    }

    /**
     * GET: the connections with their refresh state.
     */
    public function connections(Request $request): Response
    {
        return $this->guarded(function () use ($request): Response {
            $notice = $request->query->get('notice');

            return $this->connectionList($this->context(), is_string($notice) && in_array($notice, self::NOTICES, true) ? 'ui.notice.' . $notice : null);
        });
    }

    /**
     * GET | POST: add a connection (*Test connection* checks the token without storing it).
     */
    public function connectionNew(Request $request): Response
    {
        return $this->guarded(function () use ($request): Response {
            $context = $this->context();
            $this->guard->authorize($context, DnsPermission::ManageConnections);
            $form = $this->forms->create(ConnectionType::class, null, ['action' => $this->urls->generate('nowo_dns_kit_connection_new')]);
            $form->handleRequest($request);
            $check = null;
            if ($form->isSubmitted() && $form->isValid()) {
                try {
                    $token = new DnsApiToken($this->field($form, 'token'));
                    if ($this->clicked($form, 'test')) {
                        $check = $this->connections->check($context, $token);
                    } else {
                        // @igor-ignore - a service call that writes to the database, not a change of the injected service.
                        $this->connections->add($context, new ConnectionLabel($this->field($form, 'label')), $token);

                        return $this->redirect('added');
                    }
                } catch (DnsKitException|ConcurrencyConflict $e) {
                    $this->formError($form, $e);
                }
            }

            return $this->formPage('add', $form, $check, null);
        });
    }

    /**
     * GET | POST: rename a connection (version checked).
     */
    public function connectionEdit(Request $request, string $id): Response
    {
        return $this->guarded(function () use ($request, $id): Response {
            $context = $this->context();
            $view    = $this->connection($context, $id, DnsPermission::ManageConnections);
            $form    = $this->forms->create(ConnectionType::class, ['label' => $view->label, 'version' => (string) $view->version], ['with_token' => false, 'with_version' => true, 'action' => $this->urls->generate('nowo_dns_kit_connection_edit', ['id' => $id])]);
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                try {
                    $this->connections->relabel($context, $view->id, new ConnectionLabel($this->field($form, 'label')), $this->version($form));

                    return $this->redirect('relabelled');
                } catch (DnsKitException|ConcurrencyConflict $e) {
                    $this->formError($form, $e);
                }
            }

            return $this->formPage('edit', $form, null, $view->label);
        });
    }

    /**
     * GET | POST: replace a connection's token (version checked; *Test connection* checks without storing).
     */
    public function connectionToken(Request $request, string $id): Response
    {
        return $this->guarded(function () use ($request, $id): Response {
            $context = $this->context();
            $view    = $this->connection($context, $id, DnsPermission::ManageConnections);
            $form    = $this->forms->create(ConnectionType::class, ['version' => (string) $view->version], ['with_label' => false, 'with_version' => true, 'action' => $this->urls->generate('nowo_dns_kit_connection_token', ['id' => $id])]);
            $form->handleRequest($request);
            $check = null;
            if ($form->isSubmitted() && $form->isValid()) {
                try {
                    $token = new DnsApiToken($this->field($form, 'token'));
                    if ($this->clicked($form, 'test')) {
                        $check = $this->connections->check($context, $token, $view->provider);
                    } else {
                        $this->connections->replaceToken($context, $view->id, $token, $this->version($form));

                        return $this->redirect('token_replaced');
                    }
                } catch (DnsKitException|ConcurrencyConflict $e) {
                    $this->formError($form, $e);
                }
            }

            return $this->formPage('token', $form, $check, $view->label);
        });
    }

    /**
     * POST: remove a connection (CSRF, version).
     */
    public function connectionRemove(Request $request, string $id): Response
    {
        return $this->post($request, $id, 'remove', function (DnsCommandContext $context, ConnectionView $view, FormInterface $form): Response {
            // @igor-ignore - a service call that writes to the database, not a change of the injected service.
            $this->connections->remove($context, $view->id, $this->version($form));

            return $this->redirect('removed');
        });
    }

    /**
     * POST: check a connection's token again (CSRF).
     */
    public function connectionCheck(Request $request, string $id): Response
    {
        return $this->post($request, $id, 'check', function (DnsCommandContext $context, ConnectionView $view): Response {
            $this->connections->recheck($context, $view->id);

            return $this->redirect('checked');
        });
    }

    /**
     * POST: request a refresh (CSRF); records it and answers 202 at once (Q-DNS-9).
     */
    public function connectionRefresh(Request $request, string $id): Response
    {
        return $this->post($request, $id, 'refresh', function (DnsCommandContext $context, ConnectionView $view): Response {
            $this->refresher->request($context, $view->id);

            return $this->connectionList($context, 'ui.notice.refresh_requested', Response::HTTP_ACCEPTED);
        });
    }

    /**
     * GET: the zone list (snapshot).
     */
    public function zones(Request $request): Response
    {
        return $this->guarded(function () use ($request): Response {
            $context = $this->context();
            $labels  = [];
            foreach ($this->connections->list($context) as $view) {
                $labels[$view->id->value] = $view->label;
            }
            $form = $this->forms->create(ZoneFilterType::class, null, ['connections' => array_flip($labels)]);
            $form->handleRequest($request);
            $data       = $form->isSubmitted() && $form->isValid() ? (array) $form->getData() : [];
            $connection = is_string($data['connection'] ?? null) && ConnectionId::isValid($data['connection']) ? new ConnectionId($data['connection']) : null;
            $status     = is_string($data['status'] ?? null) ? ZoneStatus::tryFrom($data['status']) : null;
            $filter     = new ZoneFilter($connection, $status, is_string($data['q'] ?? null) ? $data['q'] : '', ($data['expiring'] ?? false) === true ? 30 : null, ($data['deleted'] ?? false) === true);
            $zones      = $this->reader->zones($context, $filter, $this->page($request));
            $query      = array_filter(['q' => $filter->search, 'connection' => $connection instanceof ConnectionId ? $connection->value : '', 'status' => $status !== null ? $status->value : '', 'expiring' => $filter->expiringWithinDays !== null ? '1' : '', 'deleted' => $filter->includeDeleted ? '1' : ''], static fn (string $v): bool => $v !== '');

            return $this->render('@NowoDnsKitBundle/zones.html.twig', [
                'page'        => $this->pages->zones($zones, $form->createView(), $labels, $query),
                'connections' => $labels,
                'now'         => $this->clock->now(),
                'truncated'   => $zones->truncated,
                'scan_max'    => DnsSnapshotReader::SEARCH_SCAN,
            ]);
        });
    }

    /**
     * GET: one zone with its records (snapshot).
     */
    public function zone(Request $request, string $id): Response
    {
        return $this->guarded(function () use ($request, $id): Response {
            $context = $this->context();
            $zoneId  = new ZoneSnapshotId($id);
            $zone    = $this->reader->zone($context, $zoneId);
            $form    = $this->forms->create(RecordFilterType::class);
            $form->handleRequest($request);
            $data    = $form->isSubmitted() && $form->isValid() ? (array) $form->getData() : [];
            $type    = is_string($data['type'] ?? null) ? RecordType::tryFrom($data['type']) : null;
            $filter  = new RecordFilter($type, is_string($data['q'] ?? null) ? $data['q'] : '');
            $records = $this->reader->records($context, $zoneId, $filter, $this->page($request));
            $query   = array_filter(['q' => $filter->search, 'type' => $type !== null ? $type->value : ''], static fn (string $v): bool => $v !== '');

            return $this->render('@NowoDnsKitBundle/zone.html.twig', [
                'page'      => $this->pages->zone($zone, $records, $form->createView(), $query),
                'zone'      => $zone,
                'now'       => $this->clock->now(),
                'truncated' => $records->truncated,
                'scan_max'  => DnsSnapshotReader::SEARCH_SCAN,
            ]);
        });
    }

    /**
     * Runs an action: kit failures become the answers of contract section 16.
     *
     * @param callable(): Response $action
     */
    private function guarded(callable $action): Response
    {
        try {
            return $action();
        } catch (DnsAccessDeniedException $e) {
            return $this->render('@NowoUiKit/page/show.html.twig', ['page' => $e->reason === DnsAccessDeniedException::PLAN ? $this->pages->message('ui.denied.plan_title', 'ui.denied.plan') : $this->pages->message('ui.denied.title', 'ui.denied.permission')], Response::HTTP_FORBIDDEN);
        } catch (DnsNotFoundException $e) {
            throw new NotFoundHttpException('Not found.', $e);
        } catch (DnsKitException $e) {
            // A refused query value (a search with invalid UTF-8, a bad page) is a 400 with its hint, never a 500
            // (ZFY-F10); other kit failures keep their own status.
            return $this->render('@NowoUiKit/page/show.html.twig', ['page' => $this->pages->message('ui.error.title', $this->failureKey($e))], $e instanceof DnsValidationException ? Response::HTTP_BAD_REQUEST : $e->httpStatus());
        }
    }

    /**
     * Runs a POST row action after the CSRF (and version) form is valid; a failure is shown on the list.
     *
     * @param callable(DnsCommandContext, ConnectionView, FormInterface<mixed>): Response $action
     */
    private function post(Request $request, string $id, string $kind, callable $action): Response
    {
        return $this->guarded(function () use ($request, $id, $kind, $action): Response {
            $context = $this->context();
            $view    = $this->connection($context, $id, $kind === 'refresh' ? DnsPermission::View : DnsPermission::ManageConnections);
            $form    = $this->actionForm($kind, $view, $kind === 'remove');
            $form->handleRequest($request);
            if (!$form->isSubmitted() || !$form->isValid()) {
                return $this->connectionList($context, 'ui.notice.csrf', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            try {
                return $action($context, $view, $form);
            } catch (DnsKitException|ConcurrencyConflict $e) {
                // Refusals and unknown ids keep their own answers (403 page, 404); other failures show on the list.
                return $e instanceof DnsAccessDeniedException || $e instanceof DnsNotFoundException ? throw $e : $this->connectionList($context, $this->failureKey($e), $e instanceof DnsKitException ? $e->httpStatus() : Response::HTTP_CONFLICT);
            }
        });
    }

    /**
     * The connections page.
     */
    private function connectionList(DnsCommandContext $context, ?string $notice, int $status = Response::HTTP_OK): Response
    {
        $views     = $this->connections->list($context);
        $states    = $this->reader->connectionStates($context);
        $canManage = $this->allowed($context, DnsPermission::ManageConnections);
        $now       = $this->clock->now();
        $stale     = $this->settings->settings()->staleAfterHours;
        $rows      = [];
        $actions   = [];
        foreach ($views as $view) {
            $id           = $view->id->value;
            $state        = $states[$id] ?? null;
            $rows[]       = ['id' => $id, 'view' => $view, 'state' => $state, 'running' => $state instanceof RefreshStateView && $state->isRunning($now), 'stale' => !$state instanceof RefreshStateView || $state->isStale($stale, $now)];
            $actions[$id] = [
                $this->pages->link('view', $this->urls->generate('nowo_dns_kit_zones', ['connection' => $id]), 'ui.connection.zones', 'zones'),
                $this->pages->post('refresh', $this->urls->generate('nowo_dns_kit_connection_refresh', ['id' => $id]), $this->actionForm('refresh', $view, false)->createView(), 'ui.connection.refresh_now', 'refresh'),
            ];
            if ($canManage && $this->allowed($context, DnsPermission::ManageConnections, new DnsSubjectRef($view->id))) {
                $actions[$id][] = $this->pages->post('run', $this->urls->generate('nowo_dns_kit_connection_check', ['id' => $id]), $this->actionForm('check', $view, false)->createView(), 'ui.connection.check', 'check');
                $actions[$id][] = $this->pages->link('edit', $this->urls->generate('nowo_dns_kit_connection_edit', ['id' => $id]), 'ui.connection.edit', 'edit');
                $actions[$id][] = $this->pages->link('config', $this->urls->generate('nowo_dns_kit_connection_token', ['id' => $id]), 'ui.connection.replace', 'token');
                $actions[$id][] = $this->pages->post('delete', $this->urls->generate('nowo_dns_kit_connection_remove', ['id' => $id]), $this->actionForm('remove', $view, true)->createView(), 'ui.connection.remove', 'remove');
            }
        }

        return $this->render('@NowoDnsKitBundle/connections.html.twig', [
            'page'   => $this->pages->connections($rows, $actions, $canManage),
            'notice' => $notice,
            'now'    => $now,
        ], $status);
    }

    /**
     * A connection form page with the *Test connection* result.
     *
     * @param FormInterface<mixed> $form
     */
    private function formPage(string $mode, FormInterface $form, ?TokenCheck $check, ?string $label): Response
    {
        return $this->render('@NowoDnsKitBundle/connection_form.html.twig', [
            'page'  => $this->pages->connectionForm($mode, $form->createView(), $label),
            'check' => $check,
        ], $form->isSubmitted() && $form->getErrors(true)->count() > 0 ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /**
     * The CSRF form of a POST row action (with the version for Remove).
     *
     * @return FormInterface<mixed>
     */
    private function actionForm(string $kind, ConnectionView $view, bool $withVersion): FormInterface
    {
        // The `kind` field gives the unnamed form a child, so the request handler sees it submitted.
        $builder = $this->forms->createNamedBuilder('', FormType::class, ['kind' => $kind] + ($withVersion ? ['version' => (string) $view->version] : []), [
            'action'             => $this->urls->generate('nowo_dns_kit_connection_' . $kind, ['id' => $view->id->value]),
            'method'             => 'POST',
            'csrf_field_name'    => '_token',
            'csrf_token_id'      => 'nowo_dns_kit_' . $kind . '_' . $view->id->value,
            'translation_domain' => DnsKitPages::DOMAIN,
        ]);
        $builder->add('kind', HiddenType::class);
        if ($withVersion) {
            $builder->add('version', HiddenType::class);
        }

        return $builder->getForm();
    }

    /**
     * The tenant's connection for a permission (a foreign id is not found).
     *
     * @throws DnsNotFoundException
     * @throws DnsAccessDeniedException
     */
    private function connection(DnsCommandContext $context, string $id, DnsPermission $permission): ConnectionView
    {
        $connection = new ConnectionId($id);
        foreach ($this->connections->list($context) as $view) {
            if ($view->id->equals($connection)) {
                $this->guard->authorize($context, $permission, new DnsSubjectRef($view->id));

                return $view;
            }
        }

        throw new DnsNotFoundException();
    }

    /**
     * The context of the signed-in person; no person ⇒ the firewall's login / 401.
     *
     * @throws AccessDeniedException
     */
    private function context(): DnsCommandContext
    {
        $actor  = $this->actors->current();
        $tenant = $this->tenants->current();
        if ((!$actor instanceof ActorRef && !$this->allowUnauthenticated) || !$tenant instanceof TenantRef) {
            throw new AccessDeniedException('Sign in to manage DNS.');
        }

        return DnsCommandContext::forActor($tenant, $actor);
    }

    /**
     * Whether the context may use a permission (gate and checker).
     */
    private function allowed(DnsCommandContext $context, DnsPermission $permission, ?DnsSubjectRef $subject = null): bool
    {
        try {
            $this->guard->authorize($context, $permission, $subject);

            return true;
        } catch (DnsAccessDeniedException|DnsNotFoundException) {
            return false;
        }
    }

    /**
     * Shows a kit failure on the form (translated hint; never a token or a provider message).
     *
     * @param FormInterface<mixed> $form
     */
    private function formError(FormInterface $form, DnsKitException|ConcurrencyConflict $e): void
    {
        $e instanceof DnsAccessDeniedException ? throw $e : $form->addError(new FormError($this->trans($this->failureKey($e))));
    }

    /**
     * The translation key of a failure (the reason of a validation failure when it has one; a lock conflict is
     * `ui.notice.conflict`).
     */
    private function failureKey(DnsKitException|ConcurrencyConflict $e): string
    {
        return match (true) {
            $e instanceof DnsValidationException && $e->reason !== 'invalid' => 'error.reason.' . $e->reason,
            $e instanceof DnsKitException                                    => $e->translationKey(),
            default                                                          => 'ui.notice.conflict',
        };
    }

    /**
     * Redirects to the connections with a notice (POST / redirect / GET).
     */
    private function redirect(string $notice): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate('nowo_dns_kit_connections', ['notice' => $notice]), Response::HTTP_SEE_OTHER);
    }

    /**
     * Renders a template.
     *
     * @param array<string, mixed> $context
     */
    private function render(string $template, array $context, int $status = Response::HTTP_OK): Response
    {
        return new Response($this->twig->render($template, $context), $status);
    }

    /**
     * Translates a key of the bundle domain (the key itself without a translator).
     */
    private function trans(string $key): string
    {
        return $this->translator?->trans($key, [], DnsKitPages::DOMAIN) ?? $key;
    }

    /**
     * The page of a list (`?page=`, `?per_page=`; out-of-range values give the first page / the default size).
     */
    private function page(Request $request): PageRequest
    {
        $page    = $request->query->get('page');
        $perPage = $request->query->get('per_page');
        $number  = is_numeric($page) && preg_match('/\A[1-9][0-9]{0,4}\z/D', (string) $page) === 1 ? (int) $page : 1;
        $size    = is_numeric($perPage) && in_array((int) $perPage, DnsKitPages::PER_PAGE, true) ? (int) $perPage : 50;

        return new PageRequest(min($number, PageRequest::MAX_PAGE), $size);
    }

    /**
     * A string field of a submitted form ('' when missing).
     *
     * @param FormInterface<mixed> $form
     */
    private function field(FormInterface $form, string $name): string
    {
        $value = $form->has($name) ? $form->get($name)->getData() : null;

        return is_string($value) ? $value : '';
    }

    /**
     * The version a form read with the page.
     *
     * @param FormInterface<mixed> $form
     *
     * @throws DnsValidationException `version_required`
     */
    private function version(FormInterface $form): int
    {
        $version = $this->field($form, 'version');

        return preg_match('/\A[1-9][0-9]{0,8}\z/D', $version) === 1 ? (int) $version : throw new DnsValidationException('version_required');
    }

    /**
     * Whether a submit button of the form was clicked.
     *
     * @param FormInterface<mixed> $form
     */
    private function clicked(FormInterface $form, string $name): bool
    {
        $button = $form->has($name) ? $form->get($name) : null;

        return $button instanceof ClickableInterface && $button->isClicked();
    }
}
