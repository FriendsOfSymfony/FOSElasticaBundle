<?php

/*
 * This file is part of the FOSElasticaBundle package.
 *
 * (c) FriendsOfSymfony <https://friendsofsymfony.github.com/>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FOS\ElasticaBundle\Elastica;

use Elastic\Elasticsearch\Exception\ClientResponseException;
use Elastic\Elasticsearch\Exception\ElasticsearchException;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Elastic\Transport\Client\Curl;
use Elastica\Client as BaseClient;
use Elastica\Exception\ClientException;
use FOS\ElasticaBundle\Event\ElasticaRequestExceptionEvent;
use FOS\ElasticaBundle\Event\PostElasticaRequestEvent;
use FOS\ElasticaBundle\Event\PreElasticaRequestEvent;
use FOS\ElasticaBundle\Logger\ElasticaLogger;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Extends the default Elastica client to provide logging for errors that occur
 * during communication with ElasticSearch.
 *
 * @author Gordon Franke <info@nevalon.de>
 */
class Client extends BaseClient implements ResetInterface
{
    public function __construct(array|string $config = [], private readonly array $forbiddenCodes = [400, 403, 404], ?LoggerInterface $logger = null)
    {
        // Reroute deprecated http_client_options.headers via Transport::setHeader so it works for any
        // PSR-18 client — elastic-transport's bundled Curl client ValueErrors on string keys in curl_setopt_array.
        $headers = [];
        if (\is_array($config) && \is_array($config['transport_config']['http_client_options']['headers'] ?? null)) {
            $headers = $config['transport_config']['http_client_options']['headers'];
            unset($config['transport_config']['http_client_options']['headers']);
        }

        parent::__construct($config, $logger);

        foreach ($headers as $name => $value) {
            $this->getTransport()->setHeader($name, $value);
        }

        $this->translateOptionsForBundledCurl();
    }

    /**
     * When the active transport client is elastic-transport's bundled Curl, swap any 'timeout' string
     * key (deprecated bundle alias) to CURLOPT_TIMEOUT — otherwise curl_setopt_array ValueErrors on
     * the unknown option.
     */
    private function translateOptionsForBundledCurl(): void
    {
        if (!\class_exists(Curl::class)) {
            return;
        }

        $transportClient = $this->getTransport()->getClient();
        if (!$transportClient instanceof Curl) {
            return;
        }

        $optionsProperty = new \ReflectionProperty($transportClient, 'options');
        $options = $optionsProperty->getValue($transportClient);

        // `timeout` -> CURLOPT_TIMEOUT
        if (isset($options['timeout'])) {
            $options[\CURLOPT_TIMEOUT] = $options['timeout'];
            unset($options['timeout']);
        }

        // `connect_timeout` -> CURLOPT_CONNECTTIMEOUT
        if (isset($options['connect_timeout'])) {
            $options[\CURLOPT_CONNECTTIMEOUT] = $options['connect_timeout'];
            unset($options['connect_timeout']);
        }

        $transportClient->setOptions($options);
    }

    /**
     * Stores created indexes to avoid recreation.
     *
     * @var array<string, Index>
     */
    private array $indexCache = [];

    /**
     * Stores created index template to avoid recreation.
     *
     * @var array<string, IndexTemplate>
     */
    private array $indexTemplateCache = [];

    /**
     * Symfony's debugging Stopwatch.
     */
    private ?Stopwatch $stopwatch = null;

    private ?EventDispatcherInterface $dispatcher = null;

    public function sendRequest(RequestInterface $request): Elasticsearch
    {
        $this->stopwatch?->start('es_request', 'fos_elastica');

        $path = \ltrim($request->getUri()->getPath(), '/'); // to have the same result as in the 6.0
        $method = $request->getMethod();
        try {
            $data = \json_decode((string) $request->getBody(), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = [];
        }
        $query = [];
        \parse_str($request->getUri()->getQuery(), $query);

        $this->dispatcher?->dispatch(new PreElasticaRequestEvent($path, $method, $data, $query, $request->getHeaderLine('Content-Type')));

        $start = \microtime(true);
        try {
            $elasticResponse = parent::sendRequest($request);
            $response = $this->toElasticaResponse($elasticResponse);

            $this->dispatcher?->dispatch(new PostElasticaRequestEvent($request, $response));
        } catch (ClientResponseException $responseException) {
            $this->logQuery($path, $method, $data, $query, 0.0, 0, 0);

            $response = $responseException->getResponse();

            $this->dispatcher?->dispatch(new ElasticaRequestExceptionEvent($request, $responseException));

            if (\in_array($response->getStatusCode(), $this->forbiddenCodes, true)) {
                $body = (string) $response->getBody();
                $message = \sprintf('Error in transportInfo: response code is %s, response body is %s', $response->getStatusCode(), $body);
                throw new ClientException($message, 0, $responseException);
            }

            throw $responseException;
        } catch (ElasticsearchException $e) {
            $this->logQuery($path, $method, $data, $query, 0.0, 0, 0);

            $this->dispatcher?->dispatch(new ElasticaRequestExceptionEvent($request, $e));

            throw $e;
        }
        $end = \microtime(true);

        $responseData = $response->getData();

        if (isset($responseData['took'], $responseData['hits'])) {
            $this->logQuery($path, $method, $data, $query, $end - $start, $response->getEngineTime(), $responseData['hits']['total']['value'] ?? 0);
        } else {
            $this->logQuery($path, $method, $data, $query, $end - $start, 0, 0);
        }

        $this->stopwatch?->stop('es_request');

        return $elasticResponse;
    }

    public function getIndex(string $name): Index
    {
        return $this->indexCache[$name] ??= new Index($this, $name);
    }

    public function getIndexTemplate(string $name): IndexTemplate
    {
        return $this->indexTemplateCache[$name] ??= new IndexTemplate($this, $name);
    }

    /**
     * Sets a stopwatch instance for debugging purposes.
     */
    public function setStopwatch(?Stopwatch $stopwatch = null): void
    {
        $this->stopwatch = $stopwatch;
    }

    public function setEventDispatcher(?EventDispatcherInterface $dispatcher = null): void
    {
        $this->dispatcher = $dispatcher;
    }

    public function reset(): void
    {
        $this->indexCache = [];
        $this->indexTemplateCache = [];
        $this->stopwatch = null;
    }

    /**
     * Log the query if we have an instance of ElasticaLogger.
     *
     * @param array<mixed>|string $data
     * @param array<mixed>        $query
     */
    private function logQuery(string $path, string $method, $data, array $query, float $queryTime, int $engineMS = 0, int $itemCount = 0): void
    {
        if (!$this->_logger instanceof ElasticaLogger) {
            return;
        }

        $request = $this->getLastRequest();

        if (null === $request) {
            return;
        }

        $uri = $request->getUri();
        $connectionArray = [
            'host' => $uri->getHost(),
            'port' => $uri->getPort(),
            'transport' => $uri->getScheme(),
            'headers' => $request->getHeaders(),
        ];

        $this->_logger->logQuery($path, $method, $data, $queryTime, $connectionArray, $query, $engineMS, $itemCount);
    }
}
