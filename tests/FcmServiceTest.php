<?php

namespace NimblePHP\Firebase\Tests;

use NimblePHP\Firebase\FcmDeliveryException;
use NimblePHP\Firebase\FcmService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class FcmServiceTest extends TestCase
{

    public function testNormalizeDataStringifiesScalarsAndArrays(): void
    {
        $method = new ReflectionMethod(FcmService::class, 'normalizeData');
        $method->setAccessible(true);

        $result = $method->invoke(new FcmService(), [
            'string' => 'value',
            'int' => 5,
            'bool_true' => true,
            'bool_false' => false,
            'null' => null,
            'array' => ['a' => 1],
        ]);

        $this->assertSame('value', $result['string']);
        $this->assertSame('5', $result['int']);
        $this->assertSame('1', $result['bool_true']);
        $this->assertSame('0', $result['bool_false']);
        $this->assertSame('', $result['null']);
        $this->assertSame('{"a":1}', $result['array']);
    }

    public function testInvalidTokenResponseDetection(): void
    {
        $method = new ReflectionMethod(FcmService::class, 'isInvalidTokenResponse');
        $method->setAccessible(true);
        $service = new FcmService();

        $this->assertTrue($method->invoke($service, '', ['error' => ['message' => 'requested entity was not found']]));
        $this->assertTrue($method->invoke($service, 'The registration token is not valid', null));
        $this->assertFalse($method->invoke($service, '', ['error' => ['message' => 'INTERNAL']]));
    }

    public function testNormalizeConfigRejectsIncomplete(): void
    {
        $method = new ReflectionMethod(FcmService::class, 'normalizeConfig');
        $method->setAccessible(true);

        $this->expectException(FcmDeliveryException::class);
        $method->invoke(new FcmService(), '', 'client@example.com', 'key');
    }

    public function testNormalizeConfigNormalizesPrivateKeyNewlines(): void
    {
        $method = new ReflectionMethod(FcmService::class, 'normalizeConfig');
        $method->setAccessible(true);

        $config = $method->invoke(new FcmService(), 'project', 'client@example.com', "-----BEGIN-----\\nABC\\n-----END-----");

        $this->assertStringContainsString("\n", $config['private_key']);
        $this->assertStringNotContainsString('\\n', $config['private_key']);
    }

}
