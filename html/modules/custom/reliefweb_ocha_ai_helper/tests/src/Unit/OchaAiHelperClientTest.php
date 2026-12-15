<?php

declare(strict_types=1);

namespace Drupal\Tests\reliefweb_ocha_ai_helper\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\reliefweb_ocha_ai_helper\Dto\ContentFormatClassifyRequest;
use Drupal\reliefweb_ocha_ai_helper\Dto\TextDeduplicateEmbedRequest;
use Drupal\reliefweb_ocha_ai_helper\Enum\ContentFormatLabel;
use Drupal\reliefweb_ocha_ai_helper\Exception\OchaAiHelperRequestException;
use Drupal\reliefweb_ocha_ai_helper\Service\OchaAiHelperClient;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the ocha_ai_helper HTTP client and DTOs.
 */
#[CoversClass(OchaAiHelperClient::class)]
#[Group('reliefweb_ocha_ai_helper')]
class OchaAiHelperClientTest extends UnitTestCase {

  /**
   * BuildUrl joins base and path; empty base throws.
   */
  public function testBuildUrl(): void {
    $client = $this->buildClient('http://ocha-ai-helper/');
    $this->assertTrue($client->isConfigured());
    $this->assertSame(
      'http://ocha-ai-helper/content/format/classify',
      $client->buildUrl('content/format/classify'),
    );

    $empty = $this->buildClient('');
    $this->assertFalse($empty->isConfigured());
    $this->expectException(OchaAiHelperRequestException::class);
    $empty->buildUrl('/x');
  }

  /**
   * Classify success returns a typed response with known label enum.
   */
  public function testClassifyContentFormatSuccess(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'http://ocha-ai-helper/content/format/classify',
        $this->callback(static function (array $options): bool {
          $json = $options['json'] ?? [];
          return ($json['title'] ?? NULL) === 'Hello'
            && ($json['image_base64'] ?? NULL) === 'abc'
            && ($json['pagecount'] ?? NULL) === 3
            && !array_key_exists('language', $json);
        }),
      )
      ->willReturn(new Response(200, [], '{"label":"Map","probabilities":{"Map":0.9},"took":0.01}'));

    $client = $this->buildClient('http://ocha-ai-helper', $http);
    $response = $client->classifyContentFormat(
      new ContentFormatClassifyRequest('Hello', 'abc', 3),
      10.0,
    );
    $this->assertSame('Map', $response->label);
    $this->assertSame(ContentFormatLabel::Map, $response->labelEnum());
    $this->assertSame(0.9, $response->probability(ContentFormatLabel::Map));
  }

  /**
   * Unknown classify label yields NULL labelEnum without transport failure.
   */
  public function testClassifyUnknownLabelEnum(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->method('request')->willReturn(
      new Response(200, [], '{"label":"Not A Format","probabilities":{"Not A Format":1.0}}'),
    );
    $client = $this->buildClient('http://ocha-ai-helper', $http);
    $response = $client->classifyContentFormat(
      new ContentFormatClassifyRequest('Hello', 'abc'),
    );
    $this->assertSame('Not A Format', $response->label);
    $this->assertNull($response->labelEnum());
  }

  /**
   * Embed success returns typed vectors.
   */
  public function testEmbedTextDeduplicateSuccess(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->once())
      ->method('request')
      ->with('POST', 'http://ocha-ai-helper/text/deduplicate/embed', $this->anything())
      ->willReturn(new Response(200, [], '{"embeddings":[[0.1,0.2]],"took":0.02}'));

    $client = $this->buildClient('http://ocha-ai-helper', $http);
    $response = $client->embedTextDeduplicate(
      new TextDeduplicateEmbedRequest(['hello']),
      10.0,
    );
    $this->assertSame([[0.1, 0.2]], $response->embeddings);
  }

  /**
   * Absolute URL override uses embedTextDeduplicateToUrl.
   */
  public function testEmbedTextDeduplicateToUrl(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->once())
      ->method('request')
      ->with('POST', 'https://example.test/custom/embed', $this->anything())
      ->willReturn(new Response(200, [], '{"embeddings":[[1.0]]}'));

    $client = $this->buildClient('http://ocha-ai-helper', $http);
    $response = $client->embedTextDeduplicateToUrl(
      'https://example.test/custom/embed',
      new TextDeduplicateEmbedRequest(['x']),
    );
    $this->assertSame([[1.0]], $response->embeddings);
  }

  /**
   * Non-2xx responses throw OchaAiHelperRequestException.
   */
  public function testPostHttpErrorThrows(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->method('request')->willReturn(new Response(500, [], 'Internal Server Error'));
    $client = $this->buildClient('http://ocha-ai-helper', $http);

    try {
      $client->classifyContentFormat(new ContentFormatClassifyRequest('t', 'img'));
      $this->fail('Expected OchaAiHelperRequestException.');
    }
    catch (OchaAiHelperRequestException $exception) {
      $this->assertSame(500, $exception->statusCode);
      $this->assertSame('Internal Server Error', $exception->responseBody);
    }
  }

  /**
   * Empty base_url causes named methods to throw.
   */
  public function testEmptyBaseUrlThrows(): void {
    $client = $this->buildClient('');
    $this->expectException(OchaAiHelperRequestException::class);
    $this->expectExceptionMessage('ocha_ai_helper base_url is empty.');
    $client->embedTextDeduplicate(new TextDeduplicateEmbedRequest(['x']));
  }

  /**
   * Guzzle transport failures are wrapped.
   */
  public function testGuzzleExceptionWrapped(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->method('request')->willThrowException(
      new ConnectException('Connection refused', new Request('POST', 'https://example.test/x')),
    );
    $client = $this->buildClient('http://ocha-ai-helper', $http);

    try {
      $client->embedTextDeduplicateToUrl(
        'https://example.test/x',
        new TextDeduplicateEmbedRequest(['x']),
      );
      $this->fail('Expected OchaAiHelperRequestException.');
    }
    catch (OchaAiHelperRequestException $exception) {
      $this->assertInstanceOf(ConnectException::class, $exception->getPrevious());
    }
  }

  /**
   * Embed response with non-numeric values throws.
   */
  public function testEmbedInvalidVectorThrows(): void {
    $http = $this->createMock(ClientInterface::class);
    $http->method('request')->willReturn(
      new Response(200, [], '{"embeddings":[["bad"]]}'),
    );
    $client = $this->buildClient('http://ocha-ai-helper', $http);
    $this->expectException(OchaAiHelperRequestException::class);
    $client->embedTextDeduplicate(new TextDeduplicateEmbedRequest(['x']));
  }

  /**
   * Build a client with fixed helper config.
   */
  private function buildClient(string $base_url, ?ClientInterface $http = NULL): OchaAiHelperClient {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static function (string $key) use ($base_url) {
      return match ($key) {
        'base_url' => $base_url,
        'timeout' => 30,
        default => NULL,
      };
    });
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->with('reliefweb_ocha_ai_helper.settings')->willReturn($config);
    return new OchaAiHelperClient($factory, $http ?? $this->createMock(ClientInterface::class));
  }

}
