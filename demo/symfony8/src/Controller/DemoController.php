<?php

declare(strict_types=1);

namespace App\Controller;

use App\Form\LoginType;
use LogicException;
use Nowo\DnsKitBundle\Application\DnsConnectionServiceInterface;
use Nowo\DnsKitBundle\Application\DnsZoneServiceInterface;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Port\DnsActorResolverInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsTenantResolverInterface;
use Nowo\UiKitBundle\View\AuthPage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

use function implode;

/**
 * Demo pages: the home (the tenant's connections and, for each one, its zones live from the fake Cloudflare API) and
 * the form login. The overview calls the kit's application services with the signed-in user as the actor (the kit's
 * role checker decides; a refusal is shown, never a token); the bundle's own pages (0.2.0) live under /dns.
 */
final class DemoController extends AbstractController
{
    /**
     * Builds the controller.
     */
    public function __construct(
        private readonly DnsConnectionServiceInterface $connections,
        private readonly DnsZoneServiceInterface $zones,
        private readonly DnsTenantResolverInterface $tenants,
        private readonly DnsActorResolverInterface $actors,
    ) {
    }

    #[Route('/', name: 'demo_home', methods: ['GET'])]
    public function home(Request $request): Response
    {
        $tenant      = $this->tenants->current() ?? throw new LogicException('The demo has a single tenant.');
        $context     = DnsCommandContext::forActor($tenant, $this->actors->current());
        $connections = [];
        $error       = null;
        if ($this->getUser() !== null) {
            try {
                foreach ($this->connections->list($context) as $view) {
                    $zones = [];
                    foreach ($this->zones->listLive($context, $view->id)->items as $zone) {
                        $zones[] = ['name' => $zone->name->unicode(), 'ascii' => $zone->name->value, 'status' => $zone->status->value, 'name_servers' => implode(', ', $zone->nameServers)];
                    }
                    $connections[] = ['view' => $view, 'zones' => $zones];
                }
            } catch (DnsKitException $e) {
                $error = $e->errorCode() . ': ' . $e->getMessage();
            }
        }

        return $this->render('demo/home.html.twig', [
            'connections' => $connections,
            'error'       => $error,
            'tenant'      => $tenant->value,
            'worker'      => $request->server->has('FRANKENPHP_WORKER'),
            'commands'    => [
                'make seed   # pipes a random fake token into nowo:dns-kit:connection:add "Demo Cloudflare" --actor=admin',
                'bin/console nowo:dns-kit:connection:list',
                'bin/console nowo:dns-kit:zones:list <connection id>',
                'bin/console nowo:dns-kit:connection:check <connection id>',
                'bin/console nowo:dns-kit:refresh --all   # make refresh runs the requested ones (--requested)',
                'bin/console nowo:dns-kit:tenant:erase default   # dry run without --force',
                'bin/console nowo:dns-kit:schema-check',
            ],
        ]);
    }

    #[Route('/login', name: 'demo_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $auth): Response
    {
        $form  = $this->createForm(LoginType::class, null, [
            'action'        => $this->generateUrl('demo_login'),
            'last_username' => $auth->getLastUsername(),
            'target_path'   => $this->generateUrl('demo_home'),
        ]);
        $error = $auth->getLastAuthenticationError();

        return $this->render('@NowoUiKit/page/auth.html.twig', ['page' => new AuthPage(
            'Sign in',
            $form->createView(),
            'Demo users: admin (ROLE_ADMIN: views and manages connections) and viewer (ROLE_USER: views). Password "demo".',
            'DNS Kit demo',
            $error !== null ? 'The username or password is incorrect.' : null,
            'Sign in',
            formAttributes: ['data-turbo' => 'false', 'data-testid' => 'login-form'],
            documentTitle: 'Sign in',
        )], new Response(status: $error !== null ? 401 : 200));
    }

    #[Route('/logout', name: 'demo_logout', methods: ['GET'])]
    public function logout(): never
    {
        throw new LogicException('The firewall intercepts the logout.');
    }
}
