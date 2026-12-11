<?php

use Aurora\Modules\Contacts\Models\ContactCard;
use Aurora\System\Exceptions\ValidationException;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\ParseException;
use Sabre\VObject\Reader;

class PopulateContactsCardsTable extends Migration
{
    private const BATCH_SIZE = 500;

    public function up()
    {
        $db = Capsule::connection();

        // Run offline. The index on CardId is not unique.
        $db->table('adav_cards')->useWritePdo()
            ->select(['id', 'addressbookid', 'carddata'])
            ->chunkById(self::BATCH_SIZE, function ($cards) use ($db) {
                $existingIds = $db->table('contacts_cards')->useWritePdo()
                    ->whereIn('CardId', $cards->pluck('id')->all())
                    ->pluck('CardId')->all();
                $existing = array_fill_keys($existingIds, true);
                $groups = [];
                foreach ($cards as $card) {
                    if (isset($existing[$card->id])) {
                        continue;
                    }

                    try {
                        $vCard = Reader::read($card->carddata ?? '');
                    } catch (ParseException $error) {
                        $reason = 'vCard parse error (' . get_class($error) . ')';
                        if (preg_match('/\AInvalid Mimedir file\. Line starting at ([0-9]+)/i', $error->getMessage(), $matches)) {
                            $reason .= ' at line ' . $matches[1];
                        }
                        $this->logSkippedCard($card->id, $reason);
                        continue;
                    }

                    if (!$vCard instanceof VCard) {
                        $this->logSkippedCard($card->id, 'Expected a vCard document');
                        continue;
                    }

                    $model = new ContactCard();
                    $model->CardId = (int) $card->id;
                    $this->fillCard($model, $card->addressbookid, $vCard);
                    try {
                        $valid = $model->validate();
                    } catch (ValidationException $error) {
                        $valid = false;
                    }
                    if (!$valid) {
                        $this->logSkippedCard($card->id, 'Contact validation failed');
                        continue;
                    }

                    // Identical column sets can be inserted together without changing defaults.
                    $attributes = $model->getAttributes();
                    ksort($attributes);
                    $groups[implode(',', array_keys($attributes))][] = $attributes;
                }

                if (!$groups) {
                    return;
                }
                try {
                    $db->transaction(function () use ($db, $groups) {
                        foreach ($groups as $rows) {
                            $db->table('contacts_cards')->insert($rows);
                        }
                    });
                } catch (QueryException $error) {
                    if (!$this->isCardDataError($error)) {
                        throw $error;
                    }

                    // Retry the rolled-back batch by row to isolate rejected contacts.
                    $db->transaction(function () use ($db, $groups) {
                        foreach ($groups as $rows) {
                            foreach ($rows as $row) {
                                try {
                                    $db->table('contacts_cards')->insert($row);
                                } catch (QueryException $error) {
                                    if (!$this->isCardDataError($error)) {
                                        throw $error;
                                    }

                                    $this->logSkippedCard($row['CardId'], sprintf(
                                        'Database rejected the row (SQLSTATE %s, driver code %d)',
                                        $error->getCode(),
                                        $error->errorInfo[1] ?? 0
                                    ));
                                }
                            }
                        }
                    });
                }
            }, 'id');
    }

    public function down() {}

    private function isCardDataError(QueryException $error): bool
    {
        $stateClass = substr((string) $error->getCode(), 0, 2);
        $driverCode = (int) ($error->errorInfo[1] ?? 0);

        return in_array($stateClass, ['22', '23'], true)
            || in_array($driverCode, [1265, 1366], true);
    }

    private function logSkippedCard(int $cardId, string $reason): void
    {
        fwrite(STDERR, sprintf("contacts-migration: Skipped CardId %d: %s\n", $cardId, $reason));
    }

    // Same vCard field mapping as CardDAV updateProperties() in 9.8.7.
    private function fillCard(ContactCard $contactCard, $addressBookId, $vCard): void
    {
        $contactCard->AddressBookId = $addressBookId;
        foreach ($vCard->children() as $property) {
            switch ($property->name) {
                case 'FN':
                    $contactCard->FullName = $property->getValue();
                    break;
                case 'N':
                    $nameParts = $property->getParts();
                    $contactCard->FirstName = $nameParts[0];
                    $contactCard->LastName = $nameParts[1];
                    break;
                case 'EMAIL':
                    $type = $property['TYPE'];
                    if ($type) {
                        if ($type->has('WORK') || $type->has('INTERNET')) {
                            $contactCard->BusinessEmail = (string) $property;
                            if ($type->has('PREF')) {
                                $contactCard->PrimaryEmail = \Aurora\Modules\Contacts\Enums\PrimaryEmail::Business;
                                $contactCard->ViewEmail = $contactCard->BusinessEmail;
                            }
                        } elseif ($type->has('HOME')) {
                            $contactCard->PersonalEmail = (string) $property;
                            if ($type->has('PREF')) {
                                $contactCard->PrimaryEmail = \Aurora\Modules\Contacts\Enums\PrimaryEmail::Personal;
                                $contactCard->ViewEmail = $contactCard->PersonalEmail;
                            }
                        } elseif ($type->has('OTHER')) {
                            $contactCard->OtherEmail = (string) $property;
                            if ($type->has('PREF')) {
                                $contactCard->PrimaryEmail = \Aurora\Modules\Contacts\Enums\PrimaryEmail::Other;
                                $contactCard->ViewEmail = $contactCard->OtherEmail;
                            }
                        } elseif ($property->group && isset($vCard->{$property->group . '.X-ABLABEL'}) &&
                            strtolower((string) $vCard->{$property->group . '.X-ABLABEL'}) === '_$!<other>!$_') {
                            $contactCard->OtherEmail = (string) $property;
                            if ($type->has('PREF')) {
                                $contactCard->PrimaryEmail = \Aurora\Modules\Contacts\Enums\PrimaryEmail::Other;
                                $contactCard->ViewEmail = $contactCard->OtherEmail;
                            }
                        }
                    } else {
                        $contactCard->OtherEmail = (string) $property;
                        $contactCard->PrimaryEmail = \Aurora\Modules\Contacts\Enums\PrimaryEmail::Other;
                        $contactCard->ViewEmail = $contactCard->OtherEmail;
                    }
                    if (empty($contactCard->PrimaryEmail)) {
                        if (!empty($contactCard->BusinessEmail)) {
                            $contactCard->PrimaryEmail = \Aurora\Modules\Contacts\Enums\PrimaryEmail::Business;
                            $contactCard->ViewEmail = $contactCard->BusinessEmail;
                        } elseif (!empty($contactCard->PersonalEmail)) {
                            $contactCard->PrimaryEmail = \Aurora\Modules\Contacts\Enums\PrimaryEmail::Personal;
                            $contactCard->ViewEmail = $contactCard->PersonalEmail;
                        } elseif (!empty($contactCard->OtherEmail)) {
                            $contactCard->PrimaryEmail = \Aurora\Modules\Contacts\Enums\PrimaryEmail::Other;
                            $contactCard->ViewEmail = $contactCard->OtherEmail;
                        }
                    }
                    break;
                case 'KIND':
                case 'X-ADDRESSBOOKSERVER-KIND':
                    if (strtoupper($property->getValue()) === 'GROUP') {
                        $contactCard->IsGroup = true;
                    }
                    break;
                case 'X-FREQUENCY':
                    $contactCard->Frequency = (int) $property->getValue();
            }
        }
    }
}
