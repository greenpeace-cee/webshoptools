<?php

namespace Civi\Webshoptools\Test;

use Civi\Api4\Activity;
use Civi\Api4\CustomField;
use Civi\Api4\OptionValue;
use Civi\Test;
use Civi\Test\HeadlessInterface;
use Civi\Test\TransactionalInterface;
use PHPUnit\Framework\TestCase;

/**
 * Base class for headless webshoptools tests.
 *
 * Consumers (contract, fastactivity, sqltasks) are not installed: tests send
 * the parameters they use instead.
 *
 * @group headless
 */
abstract class WebshoptoolsTestCase extends TestCase implements HeadlessInterface, TransactionalInterface {

  /**
   * Label of the order type with value 1
   */
  protected const ORDER_TYPE_1 = 'Banner Bag - Urban Activist';

  /**
   * Label of the order type with value 2
   */
  protected const ORDER_TYPE_2 = 'T-Shirt Rainbow Warrior';

  /**
   * Fields of the "webshop_information" custom group
   */
  protected const FIELDS = [
    'order_exported_date',
    'order_type',
    'shirt_type',
    'shirt_size',
    'order_count',
    'approval_date',
    'payment_received',
    'free_order',
    'order_exported',
    'linked_contribution',
    'linked_membership',
    'multi_purpose',
  ];

  /**
   * Contact ID of the logged-in user, also used as source contact
   *
   * @var int
   */
  protected $userContactId;

  /**
   * Request globals before the test: FormWrapper changes them
   *
   * @var array
   */
  private $requestGlobals;

  public function setUpHeadless() {
    return Test::headless()
      ->installMe(__DIR__)
      ->apply();
  }

  protected function setUp(): void {
    parent::setUp();
    $this->requestGlobals = [$_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD'] ?? NULL];
    // the extension doesn't ship order types, production has its own
    foreach ([1 => self::ORDER_TYPE_1, 2 => self::ORDER_TYPE_2] as $value => $label) {
      OptionValue::create(FALSE)
        ->addValue('option_group_id:name', 'order_type')
        ->addValue('label', $label)
        ->addValue('value', $value)
        ->execute();
    }
    \CRM_Core_PseudoConstant::flush();

    $this->userContactId = $this->createContact(['first_name' => 'Logged-in', 'last_name' => 'User']);
    \CRM_Core_Session::singleton()->set('userID', $this->userContactId);
  }

  protected function tearDown(): void {
    [$_GET, $_POST, $_REQUEST, $method] = $this->requestGlobals;
    if ($method === NULL) {
      unset($_SERVER['REQUEST_METHOD']);
    }
    else {
      $_SERVER['REQUEST_METHOD'] = $method;
    }
    \CRM_Core_Session::singleton()->set('userID', NULL);
    parent::tearDown();
  }

  protected function createContact(array $values = []): int {
    return \Civi\Api4\Contact::create(FALSE)
      ->setValues($values + [
        'contact_type' => 'Individual',
        'first_name' => 'Test',
        'last_name' => 'Contact',
      ])
      ->execute()
      ->single()['id'];
  }

  /**
   * Create a membership (with its type and organization) for a contact
   */
  protected function createMembership(int $contactId): int {
    $organizationId = $this->createContact(['contact_type' => 'Organization', 'organization_name' => 'Greenpeace']);
    $typeId = \Civi\Api4\MembershipType::create(FALSE)
      ->addValue('name', 'Förderer')
      ->addValue('member_of_contact_id', $organizationId)
      ->addValue('financial_type_id:name', 'Member Dues')
      ->addValue('duration_unit', 'year')
      ->addValue('duration_interval', 1)
      ->addValue('period_type', 'rolling')
      ->execute()
      ->single()['id'];
    return \Civi\Api4\Membership::create(FALSE)
      ->addValue('contact_id', $contactId)
      ->addValue('membership_type_id', $typeId)
      ->execute()
      ->single()['id'];
  }

  protected function getFieldId(string $name): int {
    return CustomField::get(FALSE)
      ->addSelect('id')
      ->addWhere('custom_group_id:name', '=', 'webshop_information')
      ->addWhere('name', '=', $name)
      ->execute()
      ->single()['id'];
  }

  protected function getCustomTable(): string {
    return \Civi\Api4\CustomGroup::get(FALSE)
      ->addSelect('table_name')
      ->addWhere('name', '=', 'webshop_information')
      ->execute()
      ->single()['table_name'];
  }

  /**
   * ID of the activity's row in the custom value table, as used in form
   * element names (custom_N_<row id>)
   */
  protected function getCustomRowId(int $activityId): int {
    $table = $this->getCustomTable();
    $rowId = (int) \CRM_Core_DAO::singleValueQuery("SELECT id FROM `$table` WHERE entity_id = %1", [1 => [$activityId, 'Integer']]);
    $this->assertGreaterThan(0, $rowId, "activity $activityId has no webshop information");
    return $rowId;
  }

  /**
   * Replace webshop field names in $values with their API3 keys (custom_N)
   */
  protected function toApi3Params(array $values): array {
    $params = [];
    foreach ($values as $key => $value) {
      if (in_array($key, self::FIELDS, TRUE)) {
        $key = 'custom_' . $this->getFieldId($key);
      }
      $params[$key] = $value;
    }
    return $params;
  }

  /**
   * Replace webshop field names in $values with their API4 keys, and a status
   * name in status_id with status_id:name
   */
  protected function toApi4Values(array $values): array {
    $result = [];
    foreach ($values as $key => $value) {
      if (in_array($key, self::FIELDS, TRUE)) {
        $key = 'webshop_information.' . $key;
      }
      elseif ($key === 'status_id' && !is_numeric($value)) {
        $key = 'status_id:name';
      }
      $result[$key] = $value;
    }
    return $result;
  }

  /**
   * Create a webshop order through API3
   *
   * @param array $values
   *   activity params, with webshop field names as keys for custom fields
   */
  protected function createOrderApi3(array $values = []): int {
    return (int) civicrm_api3('Activity', 'create', $this->toApi3Params($values + [
      'source_contact_id' => $this->userContactId,
      'activity_type_id' => 'Webshop Order',
    ]))['id'];
  }

  protected function updateOrderApi3(int $id, array $values): void {
    civicrm_api3('Activity', 'create', ['id' => $id] + $this->toApi3Params($values));
  }

  /**
   * Create a webshop order through API4
   *
   * @param array $values
   *   activity values, with webshop field names as keys for custom fields
   */
  protected function createOrderApi4(array $values = []): int {
    return Activity::create(FALSE)
      ->setValues($this->toApi4Values($values + [
        'source_contact_id' => $this->userContactId,
        'activity_type_id:name' => 'Webshop Order',
      ]))
      ->execute()
      ->single()['id'];
  }

  protected function updateOrderApi4(int $id, array $values): void {
    Activity::update(FALSE)
      ->addWhere('id', '=', $id)
      ->setValues($this->toApi4Values($values))
      ->execute();
  }

  /**
   * Subject, status name and webshop fields (by name) of an activity
   */
  protected function getOrder(int $id): array {
    $activity = Activity::get(FALSE)
      ->addSelect('subject', 'status_id:name', 'webshop_information.*')
      ->addWhere('id', '=', $id)
      ->execute()
      ->single();
    $order = [
      'subject' => $activity['subject'],
      'status' => $activity['status_id:name'],
    ];
    foreach (self::FIELDS as $field) {
      $order[$field] = $activity['webshop_information.' . $field];
    }
    return $order;
  }

  /**
   * Assert that a date was set between $since and now
   */
  protected function assertDateIsRecent(?string $date, int $since): void {
    $this->assertNotEmpty($date);
    $timestamp = strtotime($date);
    $this->assertGreaterThanOrEqual($since, $timestamp, "$date is older than the test");
    $this->assertLessThanOrEqual(time(), $timestamp, "$date is in the future");
  }

}
