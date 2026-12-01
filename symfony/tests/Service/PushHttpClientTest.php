<?php

namespace App\Tests\Service;

use App\Service\PushEndpointResolver;
use App\Service\PushHttpClient;
use Nyholm\Psr7\Request;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PushHttpClientTest extends TestCase
{
    public function testPinsPublicAddressDisablesProxyAndDoesNotFollowRedirects(): void
    {
        $resolver = $this->createMock(PushEndpointResolver::class);
        $resolver->method('resolve')->with('fcm.googleapis.com')->willReturn('8.8.8.8');
        $options = null;
        $transport = new MockHttpClient(function (string $method, string $url, array $requestOptions) use (&$options): MockResponse {
            $options = $requestOptions;

            return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://127.0.0.1/']]);
        });
        $client = new PushHttpClient($resolver, $transport);
        $response = $client->sendRequest(new Request('POST', 'https://fcm.googleapis.com/secret'));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(['fcm.googleapis.com' => '8.8.8.8'], $options['resolve']);
        self::assertSame('', $options['proxy']);
        self::assertSame(0, $options['max_redirects']);
        self::assertTrue($options['verify_peer']);
        self::assertTrue($options['verify_host']);
    }

    public function testRejectsPrivateOrMissingDnsBeforeConnecting(): void
    {
        foreach (['127.0.0.1', '10.0.0.1', '169.254.169.254', '::1', 'fc00::1', null] as $address) {
            $resolver = $this->createMock(PushEndpointResolver::class);
            $resolver->method('resolve')->willReturn($address);
            $transport = new MockHttpClient();
            $client = new PushHttpClient($resolver, $transport);
            try {
                $client->sendRequest(new Request('POST', 'https://fcm.googleapis.com/secret'));
                self::fail('Private or missing DNS resolution must be rejected.');
            } catch (ClientExceptionInterface $exception) {
                self::assertStringNotContainsString('secret', $exception->getMessage());
                self::assertSame(0, $transport->getRequestsCount());
            }
        }
    }

    public function testRejectsUntrustedDestinationAndHostOverride(): void
    {
        $resolver = $this->createMock(PushEndpointResolver::class);
        $resolver->expects(self::never())->method('resolve');
        $client = new PushHttpClient($resolver, new MockHttpClient());
        foreach ([
            new Request('POST', 'https://evil.example/'),
            new Request('GET', 'https://fcm.googleapis.com/'),
            new Request('POST', 'https://fcm.googleapis.com/', ['Host' => 'evil.example']),
        ] as $request) {
            try {
                $client->sendRequest($request);
                self::fail('Unsafe request must be rejected.');
            } catch (ClientExceptionInterface) {
                self::assertTrue(true);
            }
        }
    }

    public function testRejectsChangedPrivateConnectedAddress(): void
    {
        $resolver = $this->createMock(PushEndpointResolver::class);
        $resolver->method('resolve')->willReturn('8.8.8.8');
        $transport = new MockHttpClient(new MockResponse('', ['primary_ip' => '127.0.0.1']));
        $client = new PushHttpClient($resolver, $transport);
        $this->expectException(ClientExceptionInterface::class);
        $client->sendRequest(new Request('POST', 'https://fcm.googleapis.com/secret'));
    }
}
