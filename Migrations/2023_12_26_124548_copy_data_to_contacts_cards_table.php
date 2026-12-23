<?php

use Afterlogic\DAV\Constants;
use Aurora\Modules\Contacts\Models\ContactCard;
use Aurora\System\Api;
use Aurora\System\Enums\LogLevel;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;

class CopyDataToContactsCardsTable extends Migration
{
    private const BATCH_SIZE = 100;
    private const LOG_PREFIX = 'contacts-migration-';

    protected $filterByAddressBooks = false;

    public function up()
    {
        Api::Init();
        $connection = Capsule::connection();
        $columns = ['Id', 'IdUser', 'UUID', 'ViewEmail', 'Frequency', 'Properties'];
        $storages = [];
        if ($this->filterByAddressBooks) {
            $columns = array_merge($columns, ['Storage', 'AddressBookId']);
            $storages = \Aurora\Modules\Contacts\Module::Decorator()->GetStoragesMapToAddressbooks();
        }

        $connection->table('contacts')->useWritePdo()->select($columns)
            ->chunkById(self::BATCH_SIZE, function ($rows) use ($connection, $storages) {
                $lookup = null;
                $sourceProperties = [];
                $principals = [];

                foreach ($rows as $row) {
                    $properties = $this->decodeProperties($row->Properties, $row->Id, 'source') ?? [];
                    $uid = $properties['DavContacts::UID'] ?? $row->UUID;
                    unset($properties['DavContacts::UID'], $properties['DavContacts::VCardUID']);

                    if ($row->Frequency <= 0 && !$properties) {
                        continue;
                    }

                    $principals[$row->IdUser] ??= Constants::PRINCIPALS_PREFIX . Api::getUserPublicIdById($row->IdUser);
                    $sourceProperties[$row->Id] = $properties;

                    // Keep the original predicates and bound values in each lookup so the database
                    // uses the column collations (including case-insensitive email matching).
                    $query = $connection->table('contacts_cards')
                        ->select('contacts_cards.Id', 'contacts_cards.Properties', 'contacts_cards.Frequency')
                        ->selectRaw('? AS SourceId', [$row->Id])
                        ->join('adav_addressbooks', 'contacts_cards.AddressBookId', '=', 'adav_addressbooks.id')
                        ->join('adav_cards', 'contacts_cards.CardId', '=', 'adav_cards.id')
                        ->where('adav_addressbooks.principaluri', $principals[$row->IdUser])
                        ->where('contacts_cards.ViewEmail', $row->ViewEmail)
                        ->where('adav_cards.uri', $uid . '.vcf');

                    if ($this->filterByAddressBooks) {
                        if (isset($storages[$row->Storage])) {
                            if ($storages[$row->Storage]) {
                                $query->where('adav_addressbooks.uri', $storages[$row->Storage]);
                            }
                        } elseif ($row->AddressBookId) {
                            $query->join('contacts_addressbooks', 'contacts_addressbooks.UUID', '=', 'adav_addressbooks.uri')
                                ->where('contacts_addressbooks.Id', $row->AddressBookId);
                        }
                    }

                    if ($lookup === null) {
                        $lookup = $query->useWritePdo();
                    } else {
                        $lookup->unionAll($query);
                    }
                }

                if ($lookup !== null) {
                    $matches = $lookup->get()->groupBy('SourceId');
                    $currentCards = [];

                    // Preserve source order when several legacy rows match the same destination.
                    foreach ($rows as $row) {
                        foreach ($matches->get($row->Id, []) as $card) {
                            $current = $currentCards[$card->Id] ?? [
                                'Properties' => $card->Properties,
                                'Frequency' => $card->Frequency,
                            ];
                            $changes = $this->buildChanges($row, $sourceProperties[$row->Id], $current);
                            if (!$changes) {
                                continue;
                            }

                            try {
                                ContactCard::where('Id', $card->Id)->update($changes);
                                $currentCards[$card->Id] = array_replace($current, $changes);
                            } catch (\Illuminate\Database\QueryException $error) {
                                if (!in_array(substr((string) $error->getCode(), 0, 2), ['22', '23'], true)) {
                                    throw $error;
                                }

                                Api::Log(
                                    sprintf('Contact.Id: %d; could not update card %d (SQLSTATE %s)', $row->Id, $card->Id, $error->getCode()),
                                    LogLevel::Error,
                                    self::LOG_PREFIX
                                );
                            }
                        }
                    }
                }

                Api::Log('Batch processed. Contact.Id: ' . $rows->last()->Id, LogLevel::Full, self::LOG_PREFIX);
            }, 'Id');
    }

    private function decodeProperties(?string $json, int $contactId, string $location): ?array
    {
        if ($json === null) {
            return [];
        }

        $properties = json_decode($json, true);
        if (!is_array($properties)) {
            Api::Log(
                sprintf('Contact.Id: %d; invalid %s properties', $contactId, $location),
                LogLevel::Error,
                self::LOG_PREFIX
            );

            return null;
        }

        return $properties;
    }

    private function buildChanges($row, array $properties, array $current): array
    {
        $changes = [];
        if ($properties) {
            $existing = $this->decodeProperties($current['Properties'], $row->Id, 'destination');
            if ($existing !== null) {
                $updated = array_replace($existing, $properties);
                if ($updated !== $existing) {
                    $changes['Properties'] = json_encode($updated, JSON_THROW_ON_ERROR);
                }
            }
        }

        if ($row->Frequency > 0 && (int) $row->Frequency !== (int) $current['Frequency']) {
            $changes['Frequency'] = $row->Frequency;
        }

        return $changes;
    }

    public function down() {}
}
