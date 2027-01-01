<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Service;

use Sylius\Component\Core\Model\ShopUserInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * What is sent to Emporiqa is shown to everyone, so it is built as a guest:
 * a shop whose price calculator reads the signed-in customer would otherwise
 * send that customer's own price as the public one.
 */
class GuestContext
{
    public function __construct(
        private ?TokenStorageInterface $tokenStorage = null,
    ) {}

    /**
     * @template T
     *
     * @param callable(): T $build
     *
     * @return T
     */
    public function run(callable $build): mixed
    {
        $token = $this->token();
        if ($token === null) {
            return $build();
        }

        $this->tokenStorage?->setToken(null);
        try {
            return $build();
        } finally {
            $this->tokenStorage?->setToken($token);
        }
    }

    public function isShopperSignedIn(): bool
    {
        return $this->token()?->getUser() instanceof ShopUserInterface;
    }

    private function token(): ?TokenInterface
    {
        try {
            return $this->tokenStorage?->getToken();
        } catch (\Throwable) {
            // A lazy firewall reads the session on the first call, which fails
            // once the response is out. Nobody is signed in to this request then.
            return null;
        }
    }
}
