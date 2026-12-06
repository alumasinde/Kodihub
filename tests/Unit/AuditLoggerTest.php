<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Http\Request;
use App\Core\Security\Hasher;
use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AuditLoggerTest extends TestCase
{
    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function changes(array $changes): array
    {
        $row = AuditLogger::prepare('user.updated', 'user', 7, $changes, AuditActor::system());
        self::assertIsString($row['changes']);

        $decoded = json_decode($row['changes'], true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function testDiffKeepsOnlyChangedFields(): void
    {
        $diff = AuditLogger::diff(
            ['status' => 'pending_review', 'rent' => 12000, 'title' => 'Same', 'gone' => 1],
            ['status' => 'active', 'rent' => 12000, 'title' => 'Same', 'new' => 'x'],
        );

        self::assertSame([
            'status' => ['from' => 'pending_review', 'to' => 'active'],
            'gone' => ['from' => 1, 'to' => null],
            'new' => ['from' => null, 'to' => 'x'],
        ], $diff);
    }

    public function testPhonesAndEmailsAreMaskedInsideDiffs(): void
    {
        $changes = $this->changes(AuditLogger::diff(
            ['phone_e164' => '+254712345678', 'email' => 'jane@example.com'],
            ['phone_e164' => '+254799000111', 'email' => 'mwangi@example.co.ke'],
        ));

        self::assertSame(['from' => '+2547*****678', 'to' => '+2547*****111'], $changes['phone_e164']);
        self::assertSame(['from' => 'j***@example.com', 'to' => 'm***@example.co.ke'], $changes['email']);
    }

    public function testSecretsAreDropped(): void
    {
        $changes = $this->changes([
            'password' => 'hunter2',
            'totp_secret_enc' => 'abc',
            'renew_token' => 'tok',
            'webhook_secret' => 'x',
            'contact_phone' => 'not a phone',
            'nested' => ['api_key' => 'k', 'status' => 'active'],
        ]);

        self::assertSame('[redacted]', $changes['password']);
        self::assertSame('[redacted]', $changes['totp_secret_enc']);
        self::assertSame('[redacted]', $changes['renew_token']);
        self::assertSame('[redacted]', $changes['webhook_secret']);
        self::assertSame('[redacted]', $changes['contact_phone']);
        self::assertSame(['api_key' => '[redacted]', 'status' => 'active'], $changes['nested']);
    }

    public function testOrdinaryValuesAreKept(): void
    {
        $changes = $this->changes(['status' => ['from' => 'draft', 'to' => 'active'], 'rent' => 15000, 'code' => 'bedsitter']);

        self::assertSame(['from' => 'draft', 'to' => 'active'], $changes['status']);
        self::assertSame(15000, $changes['rent']);
        self::assertSame('bedsitter', $changes['code']);
    }

    public function testHugeChangesAreTruncated(): void
    {
        $changes = $this->changes(['description' => str_repeat('a', 20000)]);

        self::assertTrue($changes['_truncated']);
        self::assertSame(['description'], $changes['keys']);
    }

    public function testNoChangesStoresNull(): void
    {
        self::assertNull(AuditLogger::prepare('user.suspended', 'user', '01ARYZ6S41TSV4RRFFQ69G5FAV', [], AuditActor::system())['changes']);
    }

    /** @return array<string, array{string, string, string|int|null}> */
    public static function badRows(): array
    {
        return [
            'action without dot' => ['suspended', 'user', 1],
            'action uppercase' => ['User.Suspended', 'user', 1],
            'action with sql' => ["user.x'; DROP", 'user', 1],
            'action too long' => ['a.' . str_repeat('b', 80), 'user', 1],
            'bad entity type' => ['user.suspended', 'User Account', 1],
            'entity id too long' => ['user.suspended', 'user', str_repeat('9', 65)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badRows')]
    public function testRejectsMalformedRows(string $action, string $type, string|int|null $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        AuditLogger::prepare($action, $type, $id, [], AuditActor::system());
    }

    public function testActorFromRequestHashesIpAndCleansUserAgent(): void
    {
        $request = (new Request('POST', '/x', headers: ['User-Agent' => "Mozilla\x00/5.0\n" . str_repeat('x', 400)]))
            ->withAttribute('client_ip', '41.90.1.2');
        $hasher = new Hasher('k');

        $actor = AuditActor::fromRequest($request, $hasher, 42);

        self::assertSame(42, $actor->userId);
        self::assertSame($hasher->keyed('ip|41.90.1.2'), $actor->ipHash);
        self::assertStringNotContainsString('41.90.1.2', (string) $actor->ipHash);
        self::assertStringStartsWith('Mozilla/5.0x', (string) $actor->userAgent);
        self::assertSame(255, mb_strlen((string) $actor->userAgent));
    }

    public function testSystemActor(): void
    {
        $actor = AuditActor::system('Worker; rm -rf');

        self::assertNull($actor->userId);
        self::assertNull($actor->ipHash);
        self::assertSame('system:workerrm-rf', $actor->userAgent);
    }
}
