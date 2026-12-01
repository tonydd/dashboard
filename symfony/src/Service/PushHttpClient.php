<?php

namespace App\Service;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class PushHttpClient implements ClientInterface
{
    public function __construct(
        private readonly PushEndpointResolver $resolver,
        private readonly ?HttpClientInterface $transport = null,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $endpoint = (string) $request->getUri();
        $host = $request->getUri()->getHost();
        if ($request->getMethod() !== 'POST' || !PushDeviceService::validEndpoint($endpoint)
            || strcasecmp($request->getHeaderLine('Host'), $host) !== 0) {
            throw new PushNetworkException($request, 'Invalid push destination.');
        }

        $ip = $this->resolver->resolve($host);
        if ($ip === null) {
            throw new PushNetworkException($request, 'Push destination could not be resolved.');
        }

        $transport = $this->transport ?? new CurlHttpClient();
        $client = new Psr18Client((new NoPrivateNetworkHttpClient($transport))->withOptions([
            'resolve' => [$host => $ip],
            'proxy' => '',
            'max_redirects' => 0,
            'verify_peer' => true,
            'verify_host' => true,
            'timeout' => 10,
            'max_duration' => 20,
            'on_progress' => static function (int $downloaded, int $size): void {
                if ($downloaded > 65536 || $size > 65536) {
                    throw new TransportException('Push response too large.');
                }
            },
        ]));

        try {
            return $client->sendRequest($request);
        } catch (\Psr\Http\Client\ClientExceptionInterface) {
            throw new PushNetworkException($request, 'Push transport failed.');
        }
    }
}

class PushNetworkException extends \RuntimeException implements NetworkExceptionInterface
{
    public function __construct(private readonly RequestInterface $request, string $message)
    {
        parent::__construct($message);
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
