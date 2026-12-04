<?php

declare(strict_types=1);

/**
 * -------------------------------------------------------------------------
 * ChangeGuard plugin for GLPI 11 & 12
 * Copyright (C) 2026 0xNath
 * License: GPL-3.0-or-later
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Changeguard;

use DateTimeImmutable;
use GlpiPlugin\Changeguard\Integrations\RealtimeAdapter;
use GlpiPlugin\Changeguard\Integrations\SiemBridgeAdapter;

/**
 * Emergency waiver allowing an authorized override of a freeze window
 * for a specific Change, with expiry and fail-open SIEM audit logging.
 */
final class Waiver
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_REVOKED = 'revoked';

    public function __construct(
        public readonly int $id,
        public readonly int $changesId,
        public readonly int $freezeWindowsId,
        public readonly int $entitiesId,
        public readonly string $status,
        public readonly int $requestedBy,
        public readonly int $approvedBy,
        public readonly string $justification,
        public readonly DateTimeImmutable $expiresAt,
        public readonly ?string $decisionNote = null,
        public readonly ?DateTimeImmutable $decidedAt = null,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): self
    {
        $expiresAt = $row['expires_at'] instanceof DateTimeImmutable
            ? $row['expires_at']
            : new DateTimeImmutable((string) ($row['expires_at'] ?? '+4 hours'));

        $decidedAt = null;
        if (isset($row['decided_at']) && $row['decided_at'] !== null && $row['decided_at'] !== '') {
            $decidedAt = $row['decided_at'] instanceof DateTimeImmutable
                ? $row['decided_at']
                : new DateTimeImmutable((string) $row['decided_at']);
        }

        return new self(
            id: (int) ($row['id'] ?? 0),
            changesId: (int) ($row['changes_id'] ?? 0),
            freezeWindowsId: (int) ($row['freezewindows_id'] ?? 0),
            entitiesId: (int) ($row['entities_id'] ?? 0),
            status: strtolower((string) ($row['status'] ?? self::STATUS_PENDING)),
            requestedBy: (int) ($row['requested_by'] ?? 0),
            approvedBy: (int) ($row['approved_by'] ?? 0),
            justification: trim((string) ($row['justification'] ?? '')),
            expiresAt: $expiresAt,
            decisionNote: isset($row['decision_note']) ? (string) $row['decision_note'] : null,
            decidedAt: $decidedAt,
        );
    }

    /**
     * Check whether this waiver validly bypasses the given freeze window at $now.
     * A waiver with freezeWindowsId === 0 applies to any freeze window on the target Change.
     */
    public function isValidFor(int $changesId, int $freezeWindowId, DateTimeImmutable $now): bool
    {
        if ($this->status !== self::STATUS_APPROVED) {
            return false;
        }
        if ($this->changesId !== $changesId) {
            return false;
        }
        if ($this->approvedBy <= 0) {
            return false;
        }
        if ($this->justification === '') {
            return false;
        }
        if ($this->expiresAt <= $now) {
            return false;
        }
        if ($this->freezeWindowsId > 0 && $this->freezeWindowsId !== $freezeWindowId) {
            return false;
        }

        return true;
    }

    /**
     * Approve a pending waiver, returning the updated immutable Waiver and emitting
     * fail-open SIEM + Realtime audit events.
     */
    public function approve(
        int $approverUserId,
        string $note,
        DateTimeImmutable $now,
        ?SiemBridgeAdapter $siem = null,
        ?RealtimeAdapter $realtime = null,
    ): self {
        if ($approverUserId <= 0) {
            throw new \InvalidArgumentException('Approver user ID must be a positive integer.');
        }
        if ($this->justification === '') {
            throw new \InvalidArgumentException('Cannot approve a waiver without a justification.');
        }

        $approved = new self(
            id: $this->id,
            changesId: $this->changesId,
            freezeWindowsId: $this->freezeWindowsId,
            entitiesId: $this->entitiesId,
            status: self::STATUS_APPROVED,
            requestedBy: $this->requestedBy,
            approvedBy: $approverUserId,
            justification: $this->justification,
            expiresAt: $this->expiresAt,
            decisionNote: trim($note),
            decidedAt: $now,
        );

        $payload = $approved->toAuditPayload('waiver_approved');
        $siem?->emit('changeguard.waiver.approved', 'high', $payload);
        $realtime?->publish('changeguard.waiver_approved', $payload);

        return $approved;
    }

    /**
     * Reject a pending waiver and emit fail-open SIEM audit log.
     */
    public function reject(
        int $approverUserId,
        string $note,
        DateTimeImmutable $now,
        ?SiemBridgeAdapter $siem = null,
    ): self {
        $rejected = new self(
            id: $this->id,
            changesId: $this->changesId,
            freezeWindowsId: $this->freezeWindowsId,
            entitiesId: $this->entitiesId,
            status: self::STATUS_REJECTED,
            requestedBy: $this->requestedBy,
            approvedBy: $approverUserId,
            justification: $this->justification,
            expiresAt: $this->expiresAt,
            decisionNote: trim($note),
            decidedAt: $now,
        );

        $siem?->emit('changeguard.waiver.rejected', 'medium', $rejected->toAuditPayload('waiver_rejected'));

        return $rejected;
    }

    /**
     * Revoke an approved waiver and emit fail-open SIEM audit log.
     */
    public function revoke(
        int $actorUserId,
        string $reason,
        DateTimeImmutable $now,
        ?SiemBridgeAdapter $siem = null,
    ): self {
        $revoked = new self(
            id: $this->id,
            changesId: $this->changesId,
            freezeWindowsId: $this->freezeWindowsId,
            entitiesId: $this->entitiesId,
            status: self::STATUS_REVOKED,
            requestedBy: $this->requestedBy,
            approvedBy: $actorUserId,
            justification: $this->justification,
            expiresAt: $this->expiresAt,
            decisionNote: trim($reason),
            decidedAt: $now,
        );

        $siem?->emit('changeguard.waiver.revoked', 'high', $revoked->toAuditPayload('waiver_revoked'));

        return $revoked;
    }

    /**
     * @return array<string, mixed>
     */
    public function toAuditPayload(string $action): array
    {
        return [
            'action'           => $action,
            'waiver_id'        => $this->id,
            'changes_id'       => $this->changesId,
            'freezewindows_id' => $this->freezeWindowsId,
            'entities_id'      => $this->entitiesId,
            'status'           => $this->status,
            'requested_by'     => $this->requestedBy,
            'approved_by'      => $this->approvedBy,
            'justification'    => $this->justification,
            'decision_note'    => $this->decisionNote,
            'expires_at'       => $this->expiresAt->format(DATE_ATOM),
            'decided_at'       => $this->decidedAt?->format(DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->toAuditPayload('snapshot');
    }
}
