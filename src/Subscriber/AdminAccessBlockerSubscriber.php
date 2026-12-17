<?php declare(strict_types=1);

namespace Torq\Shopware\Common\Subscriber;

use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

class AdminAccessBlockerSubscriber implements EventSubscriberInterface
{
    private const ENABLED_KEY = 'TorqShopwareCommon.config.restrictAdminByIP';

    private const ALLOWED_IPS_KEY = 'TorqShopwareCommon.config.restrictAdminIPList';

    private const API_PATH = 'api';

    /**
     * Admin API routes that need no token, yet sign users in or hand out admin data.
     */
    private const SIGN_IN_PATH_PREFIXES = [
        '/api/oauth/',
        '/api/_action/user/user-recovery',
        '/api/_action/import-export/file/download',
    ];

    /**
     * Runs after Symfony's RouterListener (32), which sets the route's auth_required attribute.
     */
    private const PRIORITY = 31;

    public function __construct(
        private readonly string $adminPath,
        private readonly SystemConfigService $systemConfigService,
        private readonly Environment $twig,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', self::PRIORITY],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        // The router matches the decoded path, so checks on the raw path could be bypassed with %-encoding.
        $path = rawurldecode($request->getPathInfo());
        $section = explode('/', $path, 3)[1] ?? '';

        if ($section !== $this->adminPath && $section !== self::API_PATH) {
            return;
        }

        if (!$this->systemConfigService->getBool(self::ENABLED_KEY)) {
            return;
        }

        $allowedIps = $this->allowedIps();
        if ($allowedIps === []) {
            return;
        }

        if ($section === self::API_PATH && $this->isPublicApiRoute($request, $path)) {
            return;
        }

        if ($this->isAllowed($request->getClientIp(), $allowedIps)) {
            return;
        }

        if ($section === self::API_PATH) {
            throw new NotFoundHttpException();
        }

        $event->setResponse(new Response(
            $this->twig->render('@TorqShopwareCommon/administration/error-404.html.twig'),
            Response::HTTP_NOT_FOUND
        ));
    }

    /**
     * @return list<string>
     */
    private function allowedIps(): array
    {
        $list = $this->systemConfigService->get(self::ALLOWED_IPS_KEY);
        if (!\is_string($list)) {
            return [];
        }

        return preg_split('/[\s,]+/', $list, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * @param list<string> $allowedIps
     */
    private function isAllowed(?string $clientIp, array $allowedIps): bool
    {
        if ($clientIp === null) {
            return false;
        }

        if (IpUtils::checkIp($clientIp, $allowedIps)) {
            return true;
        }

        // A dual-stack socket reports IPv4 clients as ::ffff:a.b.c.d, which IpUtils does not match against IPv4 entries.
        $mappedIpv4 = preg_replace('/^::ffff:/i', '', $clientIp);

        return $mappedIpv4 !== $clientIp
            && filter_var($mappedIpv4, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) !== false
            && IpUtils::checkIp($mappedIpv4, $allowedIps);
    }

    private function isPublicApiRoute(Request $request, string $path): bool
    {
        foreach (self::SIGN_IN_PATH_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return false;
            }
        }

        return !$request->attributes->get('auth_required', true);
    }
}
