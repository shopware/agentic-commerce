<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Identity;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/** @internal */
#[Package('framework')]
final class DoctrineDbalUcpOAuthStore
{
    private const ACCESS_TOKEN_TTL = 3600;
    private const CODE_TABLE = 'swag_agentic_commerce_ucp_oauth_code';
    private const ACCESS_TOKEN_TABLE = 'swag_agentic_commerce_ucp_oauth_access_token';
    private const REFRESH_TOKEN_TTL = 2592000;
    private const REFRESH_TOKEN_TABLE = 'swag_agentic_commerce_ucp_oauth_refresh_token';

    /**
     * Upper bound of rows removed per DELETE so a large backlog cannot produce a single unbounded
     * statement that locks the table and makes the cleanup task hang (see deleteExpiredTokens()).
     */
    private const DELETE_BATCH_SIZE = 1000;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * `$accessTokenScope` narrows the access token below the refresh token's `$scope`, for a refresh
     * request that asks for less than was granted; the refresh token keeps the full grant
     * (RFC 6749 section 6).
     */
    public function issueTokenSet(string $salesChannelId, string $clientId, string $subject, string $scope, ?string $accessTokenScope = null): OAuthTokenSet
    {
        $accessTokenScope ??= $scope;
        $accessToken = 'ucp_access_'.bin2hex(random_bytes(24));
        $refreshToken = 'ucp_refresh_'.bin2hex(random_bytes(24));
        $refreshTokenHash = $this->hashBytes($refreshToken);
        $now = $this->now();

        $this->connection->insert(self::REFRESH_TOKEN_TABLE, [
            'token_hash' => $refreshTokenHash,
            'sales_channel_id' => Uuid::fromHexToBytes($salesChannelId),
            'client_id' => $clientId,
            'subject' => $subject,
            'scope' => $scope,
            'expires_at' => time() + self::REFRESH_TOKEN_TTL,
            'revoked_at' => null,
            'created_at' => $now,
        ]);

        $this->connection->insert(self::ACCESS_TOKEN_TABLE, [
            'token_hash' => $this->hashBytes($accessToken),
            'refresh_token_hash' => $refreshTokenHash,
            'sales_channel_id' => Uuid::fromHexToBytes($salesChannelId),
            'client_id' => $clientId,
            'subject' => $subject,
            'scope' => $accessTokenScope,
            'expires_at' => time() + self::ACCESS_TOKEN_TTL,
            'created_at' => $now,
        ]);

        return new OAuthTokenSet($accessToken, $refreshToken, self::ACCESS_TOKEN_TTL, $accessTokenScope);
    }

    /**
     * Rotates `$refreshToken` and issues a new token set, or returns null when the token is unknown,
     * expired, revoked or issued to another client, or when `$scope` asks for a scope the token was
     * not granted. Presenting a rotated-out token again revokes its whole family.
     */
    public function refreshTokenSet(string $refreshToken, ?string $clientId = null, ?string $salesChannelId = null, ?string $scope = null): ?OAuthTokenSet
    {
        $refreshTokenHash = $this->hashBytes($refreshToken);
        $criteria = [
            'tokenHash' => $refreshTokenHash,
            'now' => time(),
        ];
        $salesChannelCondition = '';
        if (null !== $salesChannelId && '' !== $salesChannelId) {
            $salesChannelCondition = ' AND sales_channel_id = :salesChannelId';
            $criteria['salesChannelId'] = Uuid::fromHexToBytes($salesChannelId);
        }

        return $this->connection->transactional(function () use ($criteria, $salesChannelCondition, $clientId, $scope): ?OAuthTokenSet {
            $row = $this->connection->fetchAssociative(
                \sprintf('SELECT LOWER(HEX(sales_channel_id)) AS sales_channel_id, client_id, subject, scope, expires_at, revoked_at FROM `%s` WHERE token_hash = :tokenHash%s', self::REFRESH_TOKEN_TABLE, $salesChannelCondition),
                $criteria,
            );

            if (false === $row) {
                return null;
            }

            if (null !== $clientId && '' !== $clientId && !hash_equals((string) $row['client_id'], $clientId)) {
                return null;
            }

            if ((int) $row['expires_at'] < (int) $criteria['now']) {
                return null;
            }

            if (null !== $row['revoked_at']) {
                $this->revokeRefreshTokenFamily((string) $row['sales_channel_id'], (string) $row['client_id'], (string) $row['subject']);

                return null;
            }

            $accessTokenScope = null;
            if (null !== $scope) {
                $requested = self::scopeList($scope);
                if ([] === $requested || [] !== array_diff($requested, self::scopeList((string) $row['scope']))) {
                    return null;
                }

                $accessTokenScope = implode(' ', $requested);
            }

            $updated = $this->connection->executeStatement(
                \sprintf('UPDATE `%s` SET revoked_at = :revokedAt WHERE token_hash = :tokenHash%s AND revoked_at IS NULL AND expires_at >= :now', self::REFRESH_TOKEN_TABLE, $salesChannelCondition),
                [...$criteria, 'revokedAt' => $this->now()],
            );

            if (1 !== $updated) {
                $this->revokeRefreshTokenFamily((string) $row['sales_channel_id'], (string) $row['client_id'], (string) $row['subject']);

                return null;
            }

            return $this->issueTokenSet(
                (string) $row['sales_channel_id'],
                (string) $row['client_id'],
                (string) $row['subject'],
                (string) $row['scope'],
                $accessTokenScope,
            );
        });
    }

    /**
     * The unexpired access token `$accessToken` of the sales channel, or null.
     *
     * @return array{client_id: string, subject: string, scope: string}|null
     */
    public function findAccessToken(string $accessToken, string $salesChannelId): ?array
    {
        $row = $this->connection->fetchAssociative(
            \sprintf('SELECT client_id, subject, scope FROM `%s` WHERE token_hash = :tokenHash AND sales_channel_id = :salesChannelId AND expires_at >= :now', self::ACCESS_TOKEN_TABLE),
            [
                'tokenHash' => $this->hashBytes($accessToken),
                'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
                'now' => time(),
            ],
        );

        if (false === $row) {
            return null;
        }

        return [
            'client_id' => (string) $row['client_id'],
            'subject' => (string) $row['subject'],
            'scope' => (string) $row['scope'],
        ];
    }

    /**
     * Revokes a refresh or access token of `$clientId` (RFC 7009), whichever `$token` is.
     *
     * A refresh token revokes its whole family, the refresh tokens of the same client and buyer in the
     * sales channel, and deletes every access token issued from them. The store records no grant id,
     * so the family is the unit that also covers the access tokens issued from rotated-out refresh
     * tokens. An access token is deleted on its own.
     *
     * Returns false, revoking nothing, for a token issued to another client, and true otherwise,
     * an unknown token included (RFC 7009 section 2.2).
     */
    public function revokeToken(string $token, string $clientId, string $salesChannelId): bool
    {
        $criteria = [
            'tokenHash' => $this->hashBytes($token),
            'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
        ];

        return $this->connection->transactional(function () use ($criteria, $clientId, $salesChannelId): bool {
            $refresh = $this->connection->fetchAssociative(
                \sprintf('SELECT client_id, subject FROM `%s` WHERE token_hash = :tokenHash AND sales_channel_id = :salesChannelId', self::REFRESH_TOKEN_TABLE),
                $criteria,
            );

            if (false !== $refresh) {
                if (!hash_equals((string) $refresh['client_id'], $clientId)) {
                    return false;
                }

                $this->revokeRefreshTokenFamily($salesChannelId, $clientId, (string) $refresh['subject']);

                return true;
            }

            $access = $this->connection->fetchAssociative(
                \sprintf('SELECT client_id FROM `%s` WHERE token_hash = :tokenHash AND sales_channel_id = :salesChannelId', self::ACCESS_TOKEN_TABLE),
                $criteria,
            );

            if (false === $access) {
                return true;
            }

            if (!hash_equals((string) $access['client_id'], $clientId)) {
                return false;
            }

            $this->connection->executeStatement(
                \sprintf('DELETE FROM `%s` WHERE token_hash = :tokenHash AND sales_channel_id = :salesChannelId', self::ACCESS_TOKEN_TABLE),
                $criteria,
            );

            return true;
        });
    }

    /**
     * Purges OAuth rows that can no longer be used and returns the number of deleted rows.
     *
     * Authorization codes, which the SDK issues since 1.0 and only older installations left in the
     * plugin's own table, are removed once expired or consumed. Access tokens are removed once
     * expired. Refresh tokens are purged strictly by expiry: a revoked-but-unexpired row must be
     * retained so refresh-token reuse detection (see refreshTokenSet()) keeps working within the
     * token lifetime; expired rows can no longer trigger that path and are safe to delete.
     */
    public function deleteExpiredTokens(): int
    {
        $now = time();

        $deleted = $this->deleteInBatches(
            \sprintf('DELETE FROM `%s` WHERE expires_at < :now OR consumed_at IS NOT NULL LIMIT %d', self::CODE_TABLE, self::DELETE_BATCH_SIZE),
            ['now' => $now],
        );

        $deleted += $this->deleteInBatches(
            \sprintf('DELETE FROM `%s` WHERE expires_at < :now LIMIT %d', self::ACCESS_TOKEN_TABLE, self::DELETE_BATCH_SIZE),
            ['now' => $now],
        );

        $deleted += $this->deleteInBatches(
            \sprintf('DELETE FROM `%s` WHERE expires_at < :now LIMIT %d', self::REFRESH_TOKEN_TABLE, self::DELETE_BATCH_SIZE),
            ['now' => $now],
        );

        return $deleted;
    }

    /**
     * Runs a capped DELETE repeatedly until it clears fewer rows than the batch size, draining any
     * backlog in bounded chunks instead of one table-locking statement that could hang the task.
     *
     * @param array<string, int|string> $params
     */
    private function deleteInBatches(string $sql, array $params): int
    {
        $deleted = 0;
        do {
            $affected = (int) $this->connection->executeStatement($sql, $params);
            $deleted += $affected;
        } while ($affected >= self::DELETE_BATCH_SIZE);

        return $deleted;
    }

    /**
     * Revokes every refresh token of the client and buyer in the sales channel and deletes the access
     * tokens issued to them, so a revoked family leaves no usable token behind.
     */
    private function revokeRefreshTokenFamily(string $salesChannelId, string $clientId, string $subject): void
    {
        $family = [
            'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
            'clientId' => $clientId,
            'subject' => $subject,
        ];

        $this->connection->executeStatement(
            \sprintf('UPDATE `%s` SET revoked_at = :revokedAt WHERE sales_channel_id = :salesChannelId AND client_id = :clientId AND subject = :subject AND revoked_at IS NULL', self::REFRESH_TOKEN_TABLE),
            [...$family, 'revokedAt' => $this->now()],
        );

        $this->connection->executeStatement(
            \sprintf('DELETE FROM `%s` WHERE sales_channel_id = :salesChannelId AND client_id = :clientId AND subject = :subject', self::ACCESS_TOKEN_TABLE),
            $family,
        );
    }

    /**
     * @return list<string>
     */
    private static function scopeList(string $scope): array
    {
        return array_values(array_unique(array_filter(explode(' ', trim($scope)), static fn (string $entry): bool => '' !== $entry)));
    }

    private function hashBytes(string $value): string
    {
        return hash('sha256', $value, true);
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
