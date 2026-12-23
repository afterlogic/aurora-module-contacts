<?php

namespace Aurora\Modules\Contacts\Tests\Unit;

use Aurora\Modules\Contacts\Enums\SortField;
use Aurora\Modules\Contacts\Enums\StorageType;
use Aurora\Modules\Contacts\Models\ContactCard;
use Aurora\Modules\Contacts\Module;
use Aurora\Modules\Contacts\Settings;
use Aurora\System\Api;
use Aurora\System\Enums\SortOrder;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;

class FakeUser
{
    public $Id = 100;
    public $PublicId = 'user@example.com';
    public $Role = 0;
}

class FakeContactsDecorator
{
    public $contacts = [];
    public $lookups = [];
    public $created = [];
    public $getContactsCalls = 0;

    public function GetContactsByEmails($UserId, $Storage, $Emails, $AddressBookId = null)
    {
        $this->lookups[] = [$Storage, $Emails];

        return collect($this->contacts[$Storage] ?? [])->filter(function ($contact) use ($Emails) {
            return in_array(strtolower($contact->ViewEmail), $Emails, true);
        })->values();
    }

    public function CreateContact($Contact, $UserId)
    {
        $this->created[] = $Contact;
    }

    public function GetContacts()
    {
        $this->getContactsCalls++;

        return ['List' => []];
    }
}

class TestableModule extends Module
{
    public function collection($query, $offset, $limit)
    {
        return $this->getContactsCollection(SortField::Name, SortOrder::ASC, $offset, $limit, $query);
    }

    public function page(Settings $settings, $query, $offset, $limit)
    {
        $this->oModuleSettings = $settings;
        return $this->getContactsPage($query, SortField::Name, SortOrder::ASC, $offset, $limit, false);
    }
}

class ContactsPerformanceTest extends TestCase
{
    private $module;
    private $decorator;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $capsule->schema()->create('contacts_cards', function ($table) {
            $table->increments('Id');
            $table->integer('CardId')->default(0);
            $table->string('FullName')->default('');
            $table->string('ViewEmail')->default('');
            $table->integer('Frequency')->default(0);
        });

        Api::skipCheckUserRole(true);
        Api::GetModuleManager();

        $this->decorator = new FakeContactsDecorator();
        Api::$aModuleDecorators[TestableModule::GetName()] = $this->decorator;
        $this->module = new TestableModule(dirname(__DIR__, 4) . '/');

        (new \ReflectionProperty(Api::class, 'usersCache'))->setValue(null, [100 => new FakeUser()]);
        (new \ReflectionProperty(Api::class, 'aUserSession'))->setValue(null, ['UserId' => 100, 'AuthToken' => '']);
        (new \ReflectionProperty(Api::class, 'oAuthenticatedUser'))->setValue(null, null);
    }

    protected function tearDown(): void
    {
        Api::skipCheckUserRole(false);
        Api::$aModuleDecorators[TestableModule::GetName()] = null;
        (new \ReflectionProperty(Api::class, 'usersCache'))->setValue(null, []);
        (new \ReflectionProperty(Api::class, 'aUserSession'))->setValue(null, []);
        (new \ReflectionProperty(Api::class, 'oAuthenticatedUser'))->setValue(null, null);
    }

    private function contact($cardId, $email, $frequency)
    {
        Capsule::table('contacts_cards')->insert(['CardId' => $cardId, 'ViewEmail' => $email, 'Frequency' => $frequency]);

        return (object) ['Id' => $cardId, 'ViewEmail' => $email, 'Frequency' => $frequency];
    }

    private function frequency($cardId)
    {
        return (int) Capsule::table('contacts_cards')->where('CardId', $cardId)->value('Frequency');
    }

    public function testCollectionSelectsOnlyTheRequestedPage()
    {
        $this->contact(1, 'a@example.com', 0);
        $this->contact(2, 'b@example.com', 0);
        $this->contact(3, 'c@example.com', 0);

        $query = ContactCard::query();
        $contacts = $this->module->collection($query, 1, 1);

        $this->assertSame([2], $contacts->pluck('CardId')->all());
        $this->assertStringNotContainsString('TotalCount', $query->toSql());
    }

    public function testWindowCountHandlesPagesWithAndWithoutRows()
    {
        $this->contact(1, 'a@example.com', 0);
        $this->contact(2, 'b@example.com', 0);
        $settings = $this->getMockBuilder(Settings::class)
            ->setConstructorArgs(['Contacts'])
            ->onlyMethods(['Load', 'Save'])
            ->getMock();
        $settings->method('Load')->willReturn(true);
        $settings->expects($this->once())->method('Save')->willReturn(true);

        $connection = Capsule::connection();
        $connection->enableQueryLog();
        $query = ContactCard::query()->select('contacts_cards.*');

        [$contacts, $count] = $this->module->page($settings, $query, 1, 1);
        $this->assertSame([2], $contacts->pluck('CardId')->all());
        $this->assertSame(2, $count);
        $this->assertCount(1, $connection->getQueryLog());
        $this->assertStringContainsString('COUNT(*) OVER()', $connection->getQueryLog()[0]['query']);

        $connection->flushQueryLog();
        [$contacts, $count] = $this->module->page($settings, $query, 2, 1);
        $this->assertCount(0, $contacts);
        $this->assertSame(2, $count);
        $this->assertCount(2, $connection->getQueryLog());

        $settings->SetValue('MySQLSupportsCountOver', false);
        $settings->SetValue('WindowFunctionsDisabledForVersion', Api::VersionFull());
        $connection->flushQueryLog();
        [, $count] = $this->module->page($settings, $query, 0, 1);
        $this->assertSame(2, $count);
        $this->assertCount(2, $connection->getQueryLog());
        $this->assertStringNotContainsString('OVER()', $connection->getQueryLog()[1]['query']);

        $settings->SetValue('WindowFunctionsDisabledForVersion', 'previous-version');
        $connection->flushQueryLog();
        [, $count] = $this->module->page($settings, $query, 0, 1);
        $this->assertSame(2, $count);
        $this->assertCount(1, $connection->getQueryLog());
        $this->assertStringContainsString('COUNT(*) OVER()', $connection->getQueryLog()[0]['query']);
        $this->assertTrue($settings->GetSettingsProperty('MySQLSupportsCountOver')->Value);
        $this->assertSame('', $settings->GetSettingsProperty('WindowFunctionsDisabledForVersion')->Value);

        try {
            $this->module->page($settings, $query->whereRaw('missing_column = ?', [0]), 0, 1);
            $this->fail('The database error should propagate');
        } catch (QueryException $error) {
            $this->assertTrue($settings->GetSettingsProperty('MySQLSupportsCountOver')->Value);
        }
    }

    public function testSingleCharacterSearchDoesNotQueryContacts()
    {
        $result = $this->module->GetContactSuggestions(100, StorageType::All, 20, SortField::Name, SortOrder::ASC, 'a');

        $this->assertSame(['ContactCount' => 0, 'List' => []], $result);
        $this->assertSame(0, $this->decorator->getContactsCalls);
    }

    public function testEmptyAndLongerSearchQueryContacts()
    {
        $this->module->GetContactSuggestions(100, StorageType::All, 20, SortField::Name, SortOrder::ASC, '');
        $this->module->GetContactSuggestions(100, StorageType::All, 20, SortField::Name, SortOrder::ASC, 'ab');

        $this->assertSame(2, $this->decorator->getContactsCalls);
    }

    public function testRecipientsAreLookedUpOncePerStorage()
    {
        $this->decorator->contacts[StorageType::Personal] = [$this->contact(1, 'a@example.com', 1)];
        $this->decorator->contacts[StorageType::Collected] = [$this->contact(2, 'b@example.com', 5)];

        $result = null;
        $this->module->onAfterUseEmails(['IdUser' => 100, 'Emails' => [
            'a@example.com' => 'A',
            'b@example.com' => 'B',
            'c@example.com' => 'C',
        ]], $result);

        $this->assertSame([
            [StorageType::Personal, ['a@example.com', 'b@example.com', 'c@example.com']],
            [StorageType::Collected, ['b@example.com', 'c@example.com']],
        ], $this->decorator->lookups);
        $this->assertSame(2, $this->frequency(1));
        $this->assertSame(6, $this->frequency(2));
        $this->assertCount(1, $this->decorator->created);
        $this->assertSame('c@example.com', $this->decorator->created[0]['PersonalEmail']);
    }

    public function testPersonalContactWinsOverCollectedOne()
    {
        $this->decorator->contacts[StorageType::Personal] = [$this->contact(1, 'A@example.com', 1)];
        $this->decorator->contacts[StorageType::Collected] = [$this->contact(2, 'a@example.com', 5)];

        $result = null;
        $this->module->onAfterUseEmails(['IdUser' => 100, 'Emails' => ['a@example.com' => 'A']], $result);

        $this->assertCount(1, $this->decorator->lookups);
        $this->assertSame(2, $this->frequency(1));
        $this->assertSame(5, $this->frequency(2));
        $this->assertSame([], $this->decorator->created);
    }
}
