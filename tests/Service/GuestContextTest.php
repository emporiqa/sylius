<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Tests\Service;

use Emporiqa\SyliusPlugin\Service\GuestContext;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\ShopUserInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

class GuestContextTest extends TestCase
{
    private TokenStorage $tokens;

    private GuestContext $guest;

    protected function setUp(): void
    {
        $this->tokens = new TokenStorage();
        $this->guest = new GuestContext($this->tokens);
    }

    private function signIn(): TokenInterface
    {
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($this->createMock(ShopUserInterface::class));
        $this->tokens->setToken($token);

        return $token;
    }

    public function testNobodyIsSignedInDuringTheBuildAndTheShopperIsAfterIt(): void
    {
        $token = $this->signIn();

        $this->assertNull($this->guest->run(fn () => $this->tokens->getToken()));
        $this->assertSame($token, $this->tokens->getToken());
    }

    public function testTheShopperIsPutBackWhenTheBuildFails(): void
    {
        $token = $this->signIn();

        try {
            $this->guest->run(fn () => throw new \RuntimeException('boom'));
            $this->fail('the exception reaches the caller');
        } catch (\RuntimeException) {
        }

        $this->assertSame($token, $this->tokens->getToken());
    }

    public function testOnlyAShopUserCountsAsAShopper(): void
    {
        $this->assertFalse($this->guest->isShopperSignedIn());

        $this->tokens->setToken($this->createMock(TokenInterface::class));
        $this->assertFalse($this->guest->isShopperSignedIn(), 'an admin');

        $this->signIn();
        $this->assertTrue($this->guest->isShopperSignedIn());
    }

    /** A lazy firewall first reads the session when asked, which fails once the response is out; the change must still be sent. */
    public function testASessionThatCanNoLongerBeReadIsAGuest(): void
    {
        $this->tokens->setInitializer(fn () => throw new \RuntimeException('headers already sent'));

        $this->assertSame('built', $this->guest->run(fn () => 'built'));
    }

    public function testWithoutTokenStorageItOnlyBuilds(): void
    {
        $this->assertSame('built', (new GuestContext())->run(fn () => 'built'));
    }
}
