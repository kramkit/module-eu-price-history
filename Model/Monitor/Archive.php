<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Monitor;

use JsonException;
use KramKit\EuPriceHistory\Model\Campaign\Proof;
use KramKit\EuPriceHistory\Model\Input;
use KramKit\EuPriceHistory\Model\Policy\Rules;
use Magento\Framework\Exception\LocalizedException;
use TypeError;
use ValueError;

class Archive
{
    /**
     * @param Proof $proof
     * @param Rules $rules
     * @param Input $input
     */
    public function __construct(
        private readonly Proof $proof,
        private readonly Rules $rules,
        private readonly Input $input
    ) {
    }

    /**
     * Replay the archive and use the replayed decision for the quote in the approved group.
     *
     * @param array $record
     * @return array{projection: ?array, code: ?string}
     */
    public function inspect(array $record): array
    {
        if ($record['snapshot'] === null) {
            return ['projection' => null, 'code' => 'archive_size_limit'];
        }
        try {
            $archive = json_decode($record['snapshot'], true, 32, JSON_THROW_ON_ERROR);
            $request = $archive['request'] ?? null;
            $decision = $archive['decision'] ?? null;
            if (!is_array($request) || !is_array($decision) || !$this->validEvidence($decision['intervals'] ?? null)
                || !$this->matchesScope($record, $request, $decision)
            ) {
                return ['projection' => null, 'code' => 'policy_archive_invalid'];
            }
            $replayed = $this->proof->replay($record);
            $identity = array_intersect_key(
                $decision,
                array_flip(['product_id', 'sku', 'country', 'currency', 'selection', 'customer_group_id'])
            );
            $projection = $this->proof->projection(
                $replayed + $identity + ['intervals' => $decision['intervals']],
                $record['ends_at'],
                $request['code'],
                $record['starts_at'],
                ($request['shopper_chart'] ?? false) === true
            );
        } catch (JsonException | LocalizedException | TypeError | ValueError) {
            return ['projection' => null, 'code' => 'policy_archive_invalid'];
        }
        $published = json_decode($record['display_data'], true, 16);
        $same = is_array($published) && count($published) === count($projection)
            && array_replace($projection, $published) === $projection;
        return ['projection' => $projection, 'code' => $same ? null : 'display_projection_changed'];
    }

    /**
     * Ensure the archive is structurally safe to replay.
     *
     * @param mixed $rows
     * @return bool
     */
    private function validEvidence(mixed $rows): bool
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            return false;
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['from_utc'] ?? null)
                || !is_string($row['until_utc'] ?? null) || !is_string($row['gross_price'] ?? null)
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Match the frozen request and decision to the row that the storefront selects.
     *
     * @param array $record
     * @param array $request
     * @param array $decision
     * @return bool
     */
    private function matchesScope(array $record, array $request, array $decision): bool
    {
        $group = (int)($record['customer_group_id'] ?? 0);
        if (($decision['customer_group_id'] ?? 0) !== $group
            || (string)($request['customer_group_id'] ?? 0) !== (string)$group
        ) {
            return false;
        }
        foreach (['store_id', 'website_id', 'product_id'] as $column) {
            if (($decision[$column] ?? null) !== (int)$record[$column]) {
                return false;
            }
        }
        foreach (['sku', 'country', 'currency', 'selection'] as $column) {
            if (($decision[$column] ?? null) !== $record[$column]
                || (($request[$column] ?? null) !== $record[$column]
                    && !($column === 'currency' && ($request[$column] ?? null) === ''))
            ) {
                return false;
            }
        }
        if (!is_string($request['start'] ?? null) || !is_string($request['end'] ?? null)
            || !is_string($request['code'] ?? null) || !preg_match('/\A[A-Za-z0-9_.-]{0,64}\z/', $request['code'])
            || ($request['policy']['market'] ?? null) !== $record['country']
        ) {
            return false;
        }
        $window = $this->rules->window($request['start'], $request['policy']);
        $sequenceEnd = $request['policy']['sequence_ends_at'] ?? null;
        return $window['from_utc'] === $record['window_start'] && $window['until_utc'] === $record['starts_at']
            && $this->input->time($request['end']) === $record['ends_at']
            && ($sequenceEnd === null || $record['ends_at'] <= $this->input->time($sequenceEnd));
    }
}
