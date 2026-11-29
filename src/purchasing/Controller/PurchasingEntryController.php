<?php
declare(strict_types=1);

namespace MiniErp\purchasing\Controller;

use MiniErp\purchasing\Model\PurchasingDocumentModel;
use MiniErp\shared\AppError;
use MiniErp\purchasing\Id;
use MiniErp\shared\security\Actor;

final readonly class PurchasingEntryController
{
    public function __construct(private PurchasingDocumentModel $documents) {}

    /** @return list<array<string, mixed>> */
    public function list(Actor $actor, array $input, array $params, array $query): array
    {
        foreach ($query as $key => $value) {
            if ($key !== 'doc_id') {
                throw new AppError('VALIDATION_ERROR', 'Only the doc_id query parameter is supported.');
            }
        }
        return $this->documents->listEntries($actor, isset($query['doc_id']) ? Id::fromRoute($query['doc_id'], 'doc_id') : null);
    }

    /** @return array<string, mixed> */
    public function get(Actor $actor, array $input, array $params, array $query): array
    {
        $record = Id::fromRoute($params['record'], 'record');
        if ($query !== []) {
            throw new AppError('VALIDATION_ERROR', 'No query parameters are supported.');
        }
        $entry = $this->documents->findEntry($actor, $record);
        if ($entry === null) {
            throw new AppError('NOT_FOUND', 'Document entry not found.', 404);
        }
        return $entry;
    }
}
