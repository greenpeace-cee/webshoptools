<?php

namespace Civi\Webshoptools;

use Civi\Api4\Activity;
use Civi\Api4\Contact;
use Civi\Api4\Contribution;
use Civi\Api4\CustomField;
use Civi\Api4\Membership;
use Civi\Api4\MembershipType;
use Civi\Test;
use Civi\Test\HeadlessInterface;
use Civi\Webshoptools\Test\LogCapture;
use PHPUnit\Framework\TestCase;

/**
 * Upgrade step that adds the foreign keys of the linked fields.
 *
 * Not transactional: the step alters tables, which commits. tearDown()
 * restores the schema and deletes the data.
 *
 * @group headless
 */
class UpgraderTest extends TestCase implements HeadlessInterface {

  /**
   * Column definitions of the linked fields before the upgrade
   */
  private const COLUMN_SIGNED = 'int(11) DEFAULT NULL';

  private const COLUMN_UNSIGNED = 'int(10) unsigned DEFAULT NULL';

  /**
   * @var string
   */
  private $table;

  /**
   * Column names by field name
   *
   * @var string[]
   */
  private $columns = [];

  /**
   * Records created by the test, by entity, to delete in tearDown()
   *
   * @var array
   */
  private $created = [];

  /**
   * @var \Civi\Webshoptools\Test\LogCapture|null
   */
  private $logCapture;

  public function setUpHeadless() {
    return Test::headless()
      ->installMe(__DIR__)
      ->apply();
  }

  protected function setUp(): void {
    parent::setUp();
    $fields = CustomField::get(FALSE)
      ->addSelect('name', 'column_name', 'custom_group_id.table_name')
      ->addWhere('custom_group_id.name', '=', 'webshop_information')
      ->addWhere('name', 'IN', ['linked_membership', 'linked_contribution'])
      ->execute();
    foreach ($fields as $field) {
      $this->table = $field['custom_group_id.table_name'];
      $this->columns[$field['name']] = $field['column_name'];
    }
  }

  protected function tearDown(): void {
    if ($this->logCapture) {
      $this->logCapture->stop();
    }
    \CRM_Webshoptools_Upgrader::addForeignKey('linked_membership');
    \CRM_Webshoptools_Upgrader::addForeignKey('linked_contribution');
    if (!empty($this->created['MembershipType'])) {
      // creating a membership type adds a price field and value, deleting it doesn't remove them
      $priceFieldIds = \Civi\Api4\PriceFieldValue::get(FALSE)
        ->addSelect('price_field_id')
        ->addWhere('membership_type_id', 'IN', $this->created['MembershipType'])
        ->execute()
        ->column('price_field_id');
      $this->created['PriceFieldValue'] = \Civi\Api4\PriceFieldValue::get(FALSE)
        ->addWhere('membership_type_id', 'IN', $this->created['MembershipType'])
        ->execute()
        ->column('id');
      $this->created['PriceField'] = array_unique($priceFieldIds);
    }
    foreach (['Activity', 'Contribution', 'Membership', 'PriceFieldValue', 'PriceField', 'MembershipType', 'Contact'] as $entity) {
      if (!empty($this->created[$entity])) {
        civicrm_api4($entity, 'delete', [
          'checkPermissions' => FALSE,
          'where' => [['id', 'IN', $this->created[$entity]]],
        ] + ($entity === 'Contact' ? ['useTrash' => FALSE] : []));
      }
    }
    parent::tearDown();
  }

  public function testNewInstallHasForeignKeysAndLatestRevision(): void {
    $this->assertSame(['civicrm_contribution', 'civicrm_membership'], array_values($this->getForeignKeys()));
    $this->assertSame('2000', \CRM_Core_DAO::singleValueQuery(
      "SELECT schema_version FROM civicrm_extension WHERE full_name = 'webshoptools'"
    ));
  }

  /**
   * States of an existing install before the upgrade step: field type, column
   * type, whether an invalid negative value is possible
   */
  public static function upgradeProvider(): array {
    return [
      'not reconciled yet (1.1)' => ['Int', self::COLUMN_SIGNED, TRUE],
      'reconciled' => ['EntityReference', self::COLUMN_UNSIGNED, FALSE],
      // the column change fails on negative values, after the field was saved
      'reconcile failed' => ['EntityReference', self::COLUMN_SIGNED, TRUE],
    ];
  }

  /**
   * @dataProvider upgradeProvider
   */
  public function testUpgrade(string $dataType, string $columnDefinition, bool $withNegative): void {
    $freshSchema = $this->getCreateTable();
    $freshFields = $this->getLinkedFields();
    [$membershipId, $contributionId] = $this->createLinkedRecords();
    $missingMembershipId = $this->getUnusedId('civicrm_membership');
    $missingContributionId = $this->getUnusedId('civicrm_contribution');

    $this->setUpOldSchema($dataType, $columnDefinition);
    $valid = $this->createOrder($membershipId, $contributionId);
    $missing = $this->createOrder($missingMembershipId, $missingContributionId);
    $empty = $this->createOrder(NULL, NULL);
    $negative = $withNegative ? $this->createOrder(-5, 0) : NULL;
    $expectedWarnings = array_merge(
      ["webshoptools: removed linked_membership $missingMembershipId from activity $missing: no Membership with that ID"],
      $negative ? ["webshoptools: removed linked_membership -5 from activity $negative: no Membership with that ID"] : [],
      ["webshoptools: removed linked_contribution $missingContributionId from activity $missing: no Contribution with that ID"],
      $negative ? ["webshoptools: removed linked_contribution 0 from activity $negative: no Contribution with that ID"] : []
    );

    $this->logCapture = LogCapture::start();
    $upgrader = \CRM_Extension_System::singleton()->getMapper()->getUpgrader('webshoptools');
    $this->assertTrue($upgrader->upgrade_2000());

    $this->assertSame($expectedWarnings, $this->logCapture->getMessages('warning'));
    $this->assertSame($freshSchema, $this->getCreateTable());
    $this->assertSame($freshFields, $this->getLinkedFields());
    $this->assertSame([$membershipId, $contributionId], $this->getLinkedValues($valid));
    $this->assertSame([NULL, NULL], $this->getLinkedValues($missing));
    $this->assertSame([NULL, NULL], $this->getLinkedValues($empty));
    if ($withNegative) {
      $this->assertSame([NULL, NULL], $this->getLinkedValues($negative));
    }
  }

  /**
   * Schema of the linked fields as an existing install has it: the type in
   * civicrm_custom_field, the column type, and a search index instead of a
   * foreign key
   */
  private function setUpOldSchema(string $dataType, string $columnDefinition): void {
    $changes = [];
    foreach ($this->getForeignKeys() as $name => $referencedTable) {
      $changes[] = "DROP FOREIGN KEY `$name`";
      $changes[] = "DROP INDEX `$name`";
    }
    foreach ($this->columns as $column) {
      $changes[] = "MODIFY `$column` $columnDefinition";
      $changes[] = "ADD INDEX `index_$column` (`$column`)";
    }
    \CRM_Core_DAO::executeQuery("ALTER TABLE `{$this->table}` " . implode(', ', $changes));
    foreach (['linked_membership' => 'Membership', 'linked_contribution' => 'Contribution'] as $name => $entity) {
      \CRM_Core_DAO::executeQuery(
        "UPDATE civicrm_custom_field SET data_type = %1, html_type = %2, fk_entity = NULLIF(%3, '') WHERE column_name = %4",
        [
          1 => [$dataType, 'String'],
          2 => [$dataType === 'Int' ? 'Text' : 'Autocomplete-Select', 'String'],
          3 => [$dataType === 'Int' ? '' : $entity, 'String'],
          4 => [$this->columns[$name], 'String'],
        ]
      );
    }
    \Civi::cache('metadata')->clear();
  }

  /**
   * Referenced table by foreign key name, for the linked columns
   */
  private function getForeignKeys(): array {
    $dao = \CRM_Core_DAO::executeQuery(
      "SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %1 AND COLUMN_NAME IN (%2, %3)
          AND REFERENCED_TABLE_NAME IS NOT NULL
        ORDER BY REFERENCED_TABLE_NAME",
      [
        1 => [$this->table, 'String'],
        2 => [$this->columns['linked_membership'], 'String'],
        3 => [$this->columns['linked_contribution'], 'String'],
      ]
    );
    $keys = [];
    while ($dao->fetch()) {
      $keys[$dao->CONSTRAINT_NAME] = $dao->REFERENCED_TABLE_NAME;
    }
    return $keys;
  }

  /**
   * Lines of the table definition, sorted (the order of indexes depends on
   * when they were added), without the auto-increment counter
   */
  private function getCreateTable(): array {
    $dao = \CRM_Core_DAO::executeQuery("SHOW CREATE TABLE `{$this->table}`");
    $dao->fetch();
    $this->assertStringContainsString('CREATE TABLE', $dao->Create_Table);
    $lines = explode("\n", preg_replace('/ AUTO_INCREMENT=\d+/', '', $dao->Create_Table));
    $lines = array_map(function ($line) {
      return rtrim($line, ',');
    }, $lines);
    sort($lines);
    return $lines;
  }

  private function getLinkedFields(): array {
    return CustomField::get(FALSE)
      ->addSelect('name', 'data_type', 'html_type', 'fk_entity')
      ->addWhere('custom_group_id.name', '=', 'webshop_information')
      ->addWhere('name', 'IN', ['linked_membership', 'linked_contribution'])
      ->addOrderBy('name')
      ->execute()
      ->getArrayCopy();
  }

  /**
   * Create an order and set the linked IDs with SQL, as an old install may
   * have them. API4 already creates the custom row (with field defaults).
   */
  private function createOrder(?int $membershipId, ?int $contributionId): int {
    $id = Activity::create(FALSE)
      ->addValue('activity_type_id:name', 'Webshop Order')
      ->addValue('source_contact_id', $this->created['Contact'][0])
      ->addValue('status_id:name', 'Scheduled')
      ->execute()
      ->single()['id'];
    $this->created['Activity'][] = $id;
    $values = implode(', ', array_map(function (?int $value) {
      return $value === NULL ? 'NULL' : (string) $value;
    }, [$id, $membershipId, $contributionId]));
    \CRM_Core_DAO::executeQuery(
      "INSERT INTO `{$this->table}` (entity_id, `{$this->columns['linked_membership']}`, `{$this->columns['linked_contribution']}`)
        VALUES ($values)
        ON DUPLICATE KEY UPDATE `{$this->columns['linked_membership']}` = VALUES(`{$this->columns['linked_membership']}`),
          `{$this->columns['linked_contribution']}` = VALUES(`{$this->columns['linked_contribution']}`)"
    );
    return $id;
  }

  private function getLinkedValues(int $activityId): array {
    $activity = Activity::get(FALSE)
      ->addSelect('webshop_information.linked_membership', 'webshop_information.linked_contribution')
      ->addWhere('id', '=', $activityId)
      ->execute()
      ->single();
    return [$activity['webshop_information.linked_membership'], $activity['webshop_information.linked_contribution']];
  }

  /**
   * Create a contact with a membership and a contribution
   *
   * @return int[]
   *   membership ID, contribution ID
   */
  private function createLinkedRecords(): array {
    $contactId = Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Webshop')
      ->addValue('last_name', 'Customer')
      ->execute()
      ->single()['id'];
    $organizationId = Contact::create(FALSE)
      ->addValue('contact_type', 'Organization')
      ->addValue('organization_name', 'Greenpeace')
      ->execute()
      ->single()['id'];
    $this->created['Contact'] = [$contactId, $organizationId];
    $typeId = MembershipType::create(FALSE)
      ->addValue('name', 'Förderer')
      ->addValue('member_of_contact_id', $organizationId)
      ->addValue('financial_type_id:name', 'Member Dues')
      ->addValue('duration_unit', 'year')
      ->addValue('duration_interval', 1)
      ->addValue('period_type', 'rolling')
      ->execute()
      ->single()['id'];
    $this->created['MembershipType'] = [$typeId];
    $membershipId = Membership::create(FALSE)
      ->addValue('contact_id', $contactId)
      ->addValue('membership_type_id', $typeId)
      ->execute()
      ->single()['id'];
    $this->created['Membership'] = [$membershipId];
    $contributionId = Contribution::create(FALSE)
      ->addValue('contact_id', $contactId)
      ->addValue('financial_type_id:name', 'Donation')
      ->addValue('total_amount', 10)
      ->execute()
      ->single()['id'];
    $this->created['Contribution'] = [$contributionId];
    return [$membershipId, $contributionId];
  }

  private function getUnusedId(string $table): int {
    return (int) \CRM_Core_DAO::singleValueQuery("SELECT COALESCE(MAX(id), 0) + 1000 FROM `$table`");
  }

}
