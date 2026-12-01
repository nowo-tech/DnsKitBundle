<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Ui;

use Nowo\DnsKitBundle\Domain\Dto\RecordSnapshotView;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotPage;
use Nowo\DnsKitBundle\Domain\Dto\ZoneSnapshotView;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\BackLink;
use Nowo\UiKitBundle\View\Column;
use Nowo\UiKitBundle\View\Confirm;
use Nowo\UiKitBundle\View\EmptyState;
use Nowo\UiKitBundle\View\FormPage;
use Nowo\UiKitBundle\View\Label;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\UiKitBundle\View\Pagination;
use Nowo\UiKitBundle\View\ShowPage;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function is_array;
use function is_string;
use function rawurlencode;

/**
 * Builds the UiKit view models of the optional pages (contract section 16, REQ-UI-003): the connections list with its
 * row actions (POST + CSRF FormViews; Remove behind a confirm), the connection forms (primary action first, Cancel
 * second), the zone list and a zone with its records. Labels are keys of the `NowoDnsKitBundle` domain. Stateless.
 */
final readonly class DnsKitPages
{
    /** Translation domain of the pages (the bundle's, `NowoDnsKitBundle`). */
    public const DOMAIN = 'NowoDnsKitBundle';

    /** Bundle key of the pages (UiKit slots). */
    public const BUNDLE = 'nowo_dns_kit';

    /** Per-page choices of the lists. */
    public const PER_PAGE = [25, 50, 100];

    /**
     * @param string|null $layout `ui.layout` (null: UiKit's admin layout)
     */
    public function __construct(private UrlGeneratorInterface $urls, private ?string $layout = null)
    {
    }

    /**
     * A label of the bundle domain.
     *
     * @param array<string, int|string> $params
     */
    public static function label(string $key, array $params = []): Label
    {
        return new Label($key, self::DOMAIN, $params);
    }

    /**
     * The connections list.
     *
     * @param list<array<string, mixed>> $rows one array per connection (see the template)
     * @param array<string, list<Action>> $actions row actions by connection id
     */
    public function connections(array $rows, array $actions, bool $canManage): ListPage
    {
        $add = $canManage ? [Action::create($this->urls->generate('nowo_dns_kit_connection_new'), self::label('ui.connections.add'))] : [];

        return new ListPage(
            header: new PageHeader(self::label('ui.connections.title'), self::label('ui.connections.intro'), [...$add, $this->zonesLink()]),
            columns: [
                new Column('label', self::label('ui.connection.label'), required: true),
                new Column('token', self::label('ui.connection.token')),
                new Column('status', self::label('ui.connection.status')),
                new Column('scopes', self::label('ui.connection.scopes'), priority: 2),
                new Column('refresh', self::label('ui.connection.refresh')),
            ],
            rows: $rows,
            rowActions: static fn (mixed $row): array => is_array($row) && is_string($row['id'] ?? null) ? $actions[$row['id']] ?? [] : [],
            empty: new EmptyState(self::label('ui.connections.empty_title'), self::label('ui.connections.empty'), $add[0] ?? null),
            bundle: self::BUNDLE,
            layout: $this->layout,
            attributes: ['data-testid' => 'dns-connections'],
            actionsLabel: self::label('ui.actions'),
        );
    }

    /**
     * The add / relabel / replace-token form.
     */
    public function connectionForm(string $mode, FormView $form, ?string $label = null): FormPage
    {
        $list = $this->urls->generate('nowo_dns_kit_connections');

        return new FormPage(
            header: new PageHeader(self::label('ui.connection.' . $mode . '_title'), $label ?? self::label('ui.connection.' . $mode . '_intro'), back: new BackLink($list, self::label('ui.back'), 'dns-back')),
            form: $form,
            submitLabel: self::label('ui.connection.' . $mode . '_submit'),
            cancelHref: $list,
            cancelLabel: self::label('ui.cancel'),
            bundle: self::BUNDLE,
            layout: $this->layout,
            attributes: ['data-testid' => 'dns-connection-form'],
        );
    }

    /**
     * The zone list.
     *
     * @param SnapshotPage<ZoneSnapshotView> $zones
     * @param array<string, string> $connectionLabels connection id => label
     * @param array<string, int|string> $query the filter query
     */
    public function zones(SnapshotPage $zones, FormView $filters, array $connectionLabels, array $query): ListPage
    {
        $actions = [];
        foreach ($zones->items as $zone) {
            $actions[$zone->id->value] = [Action::view($this->urls->generate('nowo_dns_kit_zone', ['id' => $zone->id->value]), self::label('ui.zones.open'))];
        }

        return new ListPage(
            header: new PageHeader(self::label('ui.zones.title'), self::label('ui.zones.intro'), [$this->connectionsLink()]),
            columns: [
                new Column('name', self::label('ui.zone.name'), required: true),
                new Column('connection', self::label('ui.zone.connection'), priority: 2),
                new Column('status', self::label('ui.zone.status')),
                new Column('flags', self::label('ui.zone.flags')),
                new Column('records', self::label('ui.zone.records'), align: 'end', priority: 2),
            ],
            rows: $zones->items,
            filters: $filters,
            rowActions: static fn (mixed $zone): array => $zone instanceof ZoneSnapshotView ? $actions[$zone->id->value] ?? [] : [],
            pagination: $this->pagination($zones, 'nowo_dns_kit_zones', $query, []),
            empty: new EmptyState(self::label('ui.zones.empty_title'), self::label('ui.zones.empty')),
            filtersClearHref: $this->urls->generate('nowo_dns_kit_zones'),
            bundle: self::BUNDLE,
            layout: $this->layout,
            attributes: ['data-testid' => 'dns-zones'],
            actionsLabel: self::label('ui.actions'),
        );
    }

    /**
     * A zone with its records.
     *
     * @param SnapshotPage<RecordSnapshotView> $records
     * @param array<string, int|string> $query the filter query
     */
    public function zone(ZoneSnapshotView $zone, SnapshotPage $records, FormView $filters, array $query): ListPage
    {
        $dashboard = new Action('custom', self::label('ui.zone.dashboard'), 'https://dash.cloudflare.com/' . rawurlencode($zone->accountId) . '/' . rawurlencode($zone->name->value), icon: 'external-link', variant: 'secondary', attributes: ['target' => '_blank', 'rel' => 'noopener noreferrer', 'data-testid' => 'dns-zone-dashboard']);

        return new ListPage(
            header: new PageHeader($zone->name->unicode(), self::label('ui.zone.intro'), [$dashboard], back: new BackLink($this->urls->generate('nowo_dns_kit_zones'), self::label('ui.zones.title'), 'dns-back')),
            columns: [
                new Column('name', self::label('ui.record.name'), required: true),
                new Column('type', self::label('ui.record.type')),
                new Column('content', self::label('ui.record.content')),
                new Column('ttl', self::label('ui.record.ttl'), align: 'end', priority: 2),
                new Column('proxied', self::label('ui.record.proxied'), priority: 2),
            ],
            rows: $records->items,
            filters: $filters,
            pagination: $this->pagination($records, 'nowo_dns_kit_zone', $query, ['id' => $zone->id->value]),
            empty: new EmptyState(self::label('ui.records.empty_title'), self::label('ui.records.empty')),
            filtersClearHref: $this->urls->generate('nowo_dns_kit_zone', ['id' => $zone->id->value]),
            bundle: self::BUNDLE,
            layout: $this->layout,
            attributes: ['data-testid' => 'dns-zone'],
        );
    }

    /**
     * A message page (refused access, gate off, refresh requested).
     */
    public function message(string $titleKey, string $introKey): ShowPage
    {
        return new ShowPage(
            new PageHeader(self::label($titleKey), self::label($introKey), [$this->connectionsLink()]),
            bundle: self::BUNDLE,
            layout: $this->layout,
            attributes: ['data-testid' => 'dns-message'],
        );
    }

    /**
     * A POST row action carried by a CSRF FormView (`$kind` a UiKit action kind; `delete` goes behind a confirm).
     */
    public function post(string $kind, string $href, FormView $form, string $labelKey, string $testid): Action
    {
        if ($kind === 'delete') {
            return Action::delete($href, confirm: new Confirm(self::label('ui.connection.remove_title'), self::label('ui.connection.remove_message'), self::label('ui.connection.remove'), cancelLabel: self::label('ui.cancel')), label: self::label($labelKey), form: $form);
        }

        return new Action($kind, self::label($labelKey), $href, method: 'POST', variant: 'secondary', attributes: ['data-testid' => 'dns-action-' . $testid], form: $form);
    }

    /**
     * A GET row action (`$kind` a UiKit action kind).
     */
    public function link(string $kind, string $href, string $labelKey, string $testid): Action
    {
        return new Action($kind, self::label($labelKey), $href, attributes: ['data-testid' => 'dns-action-' . $testid]);
    }

    /**
     * The pagination of a snapshot page: numbered with "of N" when the total is exact, else previous / next only.
     *
     * @param SnapshotPage<RecordSnapshotView>|SnapshotPage<ZoneSnapshotView> $page
     * @param array<string, int|string> $query
     * @param array<string, string> $routeParams
     */
    private function pagination(SnapshotPage $page, string $route, array $query, array $routeParams): Pagination
    {
        $pagination = Pagination::fromTotal($page->total, $page->request->page, $page->request->perPage, self::PER_PAGE, 50, $route, $query, $routeParams);

        // A lower-bound total (a person's narrowed list not read to its end) is never shown as "of N" (ZGH-L1).
        return $page->exactTotal ? $pagination : $pagination->withoutTotal($page->hasMore());
    }

    /**
     * The header link to the zones.
     */
    private function zonesLink(): Action
    {
        return new Action('custom', self::label('ui.zones.title'), $this->urls->generate('nowo_dns_kit_zones'), variant: 'secondary', attributes: ['data-testid' => 'dns-zones-link']);
    }

    /**
     * The header link to the connections.
     */
    private function connectionsLink(): Action
    {
        return new Action('custom', self::label('ui.connections.title'), $this->urls->generate('nowo_dns_kit_connections'), variant: 'secondary', attributes: ['data-testid' => 'dns-connections-link']);
    }
}
