<?php

namespace Civi\Webshoptools;

use Civi\Test\FormTrait;
use Civi\Webshoptools\Test\LogCapture;
use Civi\Webshoptools\Test\WebshoptoolsTestCase;

/**
 * Validation of webshop orders: warnings or errors at the API level, errors in
 * the activity forms
 *
 * @group headless
 */
class ValidationTest extends WebshoptoolsTestCase {

  use FormTrait;

  /**
   * @var int
   */
  private $customerId;

  /**
   * @var \Civi\Webshoptools\Test\LogCapture
   */
  private $logCapture;

  protected function setUp(): void {
    parent::setUp();
    $this->customerId = $this->createContact(['first_name' => 'Webshop', 'last_name' => 'Customer']);
    $this->logCapture = LogCapture::start();
  }

  protected function tearDown(): void {
    $this->logCapture?->stop();
    // settings are cached outside the test transaction
    \Civi::settings()->revert('webshoptools_validation');
    parent::tearDown();
  }

  /**
   * Values to create (merged over a valid order), updates, fields with errors.
   * "CONTRIBUTION", "MEMBERSHIP", "CUSTOMER" and "CONTACT" stand for existing
   * records.
   */
  public static function ruleProvider(): array {
    $future = date('Y-m-d H:i:s', strtotime('+1 week'));
    return [
      'valid' => [[], [], []],
      'valid, completed' => [['status_id' => 'Completed'], [], []],
      'completed, not exported' => [
        ['status_id' => 'Completed'], [['order_exported' => FALSE, 'order_exported_date' => NULL]], ['order_exported'],
      ],
      'export date, not exported' => [['order_exported_date' => '2024-01-15'], [], ['order_exported_date']],
      'exported, no export date' => [['status_id' => 'Completed'], [['order_exported_date' => NULL]], ['order_exported_date']],
      'export date in the future' => [
        ['status_id' => 'Completed', 'order_exported' => TRUE, 'order_exported_date' => $future], [], ['order_exported_date'],
      ],
      'exported, not completed' => [['order_exported' => TRUE], [], ['status_id']],
      'reopened' => [['status_id' => 'Completed'], [['status_id' => 'Scheduled']], ['status_id']],
      'reopened, not exported' => [
        ['status_id' => 'Completed'],
        [['status_id' => 'Scheduled', 'order_exported' => FALSE, 'order_exported_date' => NULL]],
        ['status_id'],
      ],
      'no order type' => [['order_type' => NULL], [], ['order_type']],
      'no count' => [[], [['order_count' => NULL]], ['order_count']],
      'new order, empty count (default)' => [['order_count' => NULL], [], []],
      'count 0' => [['order_count' => 0], [], ['order_count']],
      'shirt type without size' => [['shirt_size' => NULL], [], ['shirt_size']],
      'shirt size without type' => [['shirt_type' => NULL], [], ['shirt_type']],
      'unknown order type' => [['order_type' => '99'], [], ['order_type']],
      'unknown shirt type and size' => [['shirt_type' => 'Z', 'shirt_size' => 'XXL'], [], ['shirt_size', 'shirt_type']],
      'free order, payment received' => [
        ['free_order' => TRUE, 'payment_received' => TRUE, 'linked_membership' => 'MEMBERSHIP'], [], ['payment_received'],
      ],
      'free order, linked contribution' => [['free_order' => TRUE, 'linked_contribution' => 'CONTRIBUTION'], [], ['linked_contribution']],
      'payment received, no link' => [['payment_received' => TRUE], [], ['payment_received']],
      'payment received, linked membership' => [['payment_received' => TRUE, 'linked_membership' => 'MEMBERSHIP'], [], []],
      'payment received, linked contribution' => [['payment_received' => TRUE, 'linked_contribution' => 'CONTRIBUTION'], [], []],
      'no contact' => [['target_contact_id' => []], [], ['target_contact_id']],
      'two contacts' => [['target_contact_id' => ['CUSTOMER', 'CONTACT']], [], ['target_contact_id']],
      'update without contacts given' => [[], [['order_count' => 2]], []],
      'no contact, update' => [['target_contact_id' => []], [['order_count' => 2]], ['target_contact_id']],
      'exported order changed (forms only)' => [['status_id' => 'Completed'], [['shirt_size' => 'XL']], []],
    ];
  }

  /**
   * @dataProvider ruleProvider
   */
  public function testWarning(array $create, array $updates, array $errorFields): void {
    $id = $this->createValidOrder($create);
    foreach ($updates as $update) {
      $this->updateOrderApi4($id, $this->replacePlaceholders($update));
    }
    $this->assertSame($errorFields, $this->getWarnedFields());
  }

  /**
   * Warnings name the order and the problem
   */
  public function testWarningMessage(): void {
    $id = $this->createValidOrder(['status_id' => 'Completed']);
    $this->updateOrderApi4($id, ['status_id' => 'Scheduled']);
    $this->assertSame(
      ["Webshop order $id: An exported order can't be reopened."],
      $this->logCapture->getMessages('warning')
    );
  }

  /**
   * A disabled order type can't be chosen, but stays on existing orders
   */
  public function testDisabledOrderType(): void {
    $id = $this->createValidOrder(['order_type' => 2]);
    \Civi\Api4\OptionValue::update(FALSE)
      ->addWhere('option_group_id:name', '=', 'order_type')
      ->addWhere('value', '=', 2)
      ->addValue('is_active', FALSE)
      ->execute();
    $this->updateOrderApi4($id, ['order_count' => 3]);
    $this->assertSame([], $this->getWarnedFields($id));
    $this->createValidOrder(['order_type' => 2]);
    $this->assertSame(['order_type'], $this->getWarnedFields());
  }

  /**
   * API3 doesn't save NULL custom values, so they don't count as given
   */
  public function testApi3NullValuesIgnored(): void {
    $id = $this->createValidOrder(['status_id' => 'Completed']);
    civicrm_api3('Activity', 'create', [
      'id' => $id,
      'custom_' . $this->getFieldId('order_type') => NULL,
      'custom_' . $this->getFieldId('order_exported_date') => NULL,
    ]);
    $this->assertSame(self::ORDER_TYPE_1 . ' Herren/S 1x', $this->getOrder($id)['subject']);
    $this->assertSame([], $this->getWarnedFields());
  }

  public function testEnforceApi4(): void {
    \Civi::settings()->set('webshoptools_validation', 'enforce');
    $id = $this->createValidOrder();
    try {
      $this->updateOrderApi4($id, ['order_count' => 0, 'shirt_size' => NULL]);
      $this->fail('The update was not rejected');
    }
    catch (\CRM_Core_Exception $e) {
      $this->assertSame(['order_count', 'shirt_size'], array_keys($e->getErrorData()['validation']));
    }
    $this->assertSame(1, $this->getOrder($id)['order_count']);
    $this->assertSame([], $this->logCapture->getMessages('warning'));
  }

  public function testEnforceApi3(): void {
    \Civi::settings()->set('webshoptools_validation', 'enforce');
    $this->expectException(\CRM_Core_Exception::class);
    $this->expectExceptionMessage('The order type is required.');
    civicrm_api3('Activity', 'create', $this->toApi3Params([
      'source_contact_id' => $this->userContactId,
      'target_contact_id' => $this->customerId,
      'activity_type_id' => 'Webshop Order',
      'order_count' => 1,
    ]));
  }

  public function testEnforceAllowsValidOrders(): void {
    \Civi::settings()->set('webshoptools_validation', 'enforce');
    $id = $this->createValidOrder();
    $this->updateOrderApi4($id, ['status_id' => 'Completed']);
    $this->assertTrue($this->getOrder($id)['order_exported']);
  }

  public function testFormErrors(): void {
    $form = $this->validateForm(NULL, 'Completed', ['order_type' => 1, 'shirt_type' => 'M', 'order_count' => 0], FALSE);
    $this->assertSame($this->sorted([
      'custom_' . $this->getFieldId('order_count') . '_-1',
      'custom_' . $this->getFieldId('shirt_size') . '_-1',
      'target_contact_id',
    ]), $this->sorted(array_keys($form->getValidationOutput())));
  }

  public static function lockedFieldProvider(): array {
    return [
      ['order_type', 2],
      ['shirt_type', 'W'],
      ['shirt_size', 'XL'],
      ['order_count', 2],
    ];
  }

  /**
   * Forms also reject changes to exported orders
   *
   * @dataProvider lockedFieldProvider
   */
  public function testFormRejectsChangesToExportedOrders(string $field, $value): void {
    $id = $this->createValidOrder(['status_id' => 'Completed']);
    $values = ['order_type' => 1, 'shirt_type' => 'M', 'shirt_size' => 'S', 'order_count' => 1, 'order_exported' => 1];
    $values[$field] = $value;
    $form = $this->validateForm($id, 'Completed', $values, TRUE);
    $row = $this->getCustomRowId($id);
    $this->assertSame(
      ['custom_' . $this->getFieldId($field) . "_$row" => "An exported order can't be changed."],
      $form->getValidationOutput()
    );
  }

  /**
   * Errors on fields the form didn't post use the order's row in the element
   * name
   */
  public function testFormErrorOnFieldNotPosted(): void {
    $id = $this->createValidOrder();
    $this->updateOrderApi4($id, ['order_count' => NULL]);
    $form = $this->validateForm($id, 'Scheduled', ['order_type' => 1, 'shirt_type' => 'M', 'shirt_size' => 'S'], TRUE);
    $this->assertSame(
      ['custom_' . $this->getFieldId('order_count') . '_' . $this->getCustomRowId($id)],
      array_keys($form->getValidationOutput())
    );
  }

  /**
   * Forms accept valid orders, including completing one
   */
  public function testFormAcceptsValidOrder(): void {
    $id = $this->createValidOrder();
    $values = ['order_type' => 1, 'shirt_type' => 'M', 'shirt_size' => 'S', 'order_count' => 2, 'order_exported' => 0];
    $form = $this->validateForm($id, 'Completed', $values, TRUE);
    $this->assertSame([], $form->getValidationOutput());
  }

  /**
   * fastactivity: CRM_Fastactivity_Form_Add posts the same fields as the core
   * form; core calls the validateForm hook with its class name.
   */
  public function testFastactivityForm(): void {
    $errors = $this->runValidateFormHook('CRM_Fastactivity_Form_Add', \CRM_Core_Action::ADD, ['target_contact_id' => '']);
    $this->assertSame(['target_contact_id' => 'An order needs exactly one contact.'], $errors);
  }

  /**
   * Forms can create one order per contact: then each order has one contact
   */
  public function testFormOneOrderPerContact(): void {
    $contacts = $this->customerId . ',' . $this->createContact();
    $errors = $this->runValidateFormHook('CRM_Activity_Form_Activity', \CRM_Core_Action::ADD, ['target_contact_id' => $contacts]);
    $this->assertSame(['target_contact_id'], array_keys($errors));
    $fields = ['target_contact_id' => $contacts, 'separation' => 'separate'];
    $this->assertSame([], $this->runValidateFormHook('CRM_Activity_Form_Activity', \CRM_Core_Action::ADD, $fields));
    $fields = ['target_contact_id' => $contacts, 'is_multi_activity' => '1'];
    $this->assertSame([], $this->runValidateFormHook('CRM_Fastactivity_Form_Add', \CRM_Core_Action::ADD, $fields));
    $fields = ['target_contact_id' => '', 'separation' => 'separate'];
    $errors = $this->runValidateFormHook('CRM_Activity_Form_Activity', \CRM_Core_Action::ADD, $fields);
    $this->assertSame(['target_contact_id'], array_keys($errors));
  }

  /**
   * The core form is also used by the contact search task "Add activity"
   * (actions other than add/update); views and deletions aren't validated
   */
  public function testFormActions(): void {
    foreach ([\CRM_Core_Action::BASIC, \CRM_Core_Action::ADVANCED, \CRM_Core_Action::PROFILE, \CRM_Core_Action::COPY] as $action) {
      $errors = $this->runValidateFormHook('CRM_Activity_Form_Activity', $action, ['target_contact_id' => '']);
      $this->assertSame(['target_contact_id'], array_keys($errors), "action $action");
    }
    foreach ([\CRM_Core_Action::VIEW, \CRM_Core_Action::DELETE, \CRM_Core_Action::RENEW] as $action) {
      $errors = $this->runValidateFormHook('CRM_Activity_Form_Activity', $action, ['target_contact_id' => '']);
      $this->assertSame([], $errors, "action $action");
    }
  }

  /**
   * Call the validateForm hook as a form for a new order does: a valid order,
   * with $fields merged over it
   *
   * @return array
   *   errors by element name
   */
  private function runValidateFormHook(string $formName, int $action, array $fields): array {
    $typeId = (int) \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_type_id', 'Webshop Order');
    $fields += [
      'activity_type_id' => $typeId,
      'status_id' => \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_status_id', 'Scheduled'),
      'target_contact_id' => (string) $this->customerId,
      'custom_' . $this->getFieldId('order_type') . '_-1' => '1',
      'custom_' . $this->getFieldId('order_count') . '_-1' => '1',
    ];
    $form = new class($action, $typeId) {

      /**
       * @var array
       */
      private $vars;

      public function __construct(int $action, int $typeId) {
        $this->vars = ['_action' => $action, '_activityId' => NULL, '_activityTypeId' => $typeId];
      }

      public function getVar($name) {
        return $this->vars[$name];
      }

    };
    $files = $errors = [];
    \CRM_Utils_Hook::validateForm($formName, $fields, $files, $form, $errors);
    return $errors;
  }

  /**
   * Create an order through API4: a valid one, with $values merged over it
   */
  private function createValidOrder(array $values = []): int {
    return $this->createOrderApi4($this->replacePlaceholders($values + [
      'status_id' => 'Scheduled',
      'order_type' => 1,
      'shirt_type' => 'M',
      'shirt_size' => 'S',
      'order_count' => 1,
      'target_contact_id' => [$this->customerId],
    ]));
  }

  private function replacePlaceholders(array $values): array {
    foreach ($values as $key => $value) {
      if (is_array($value)) {
        $values[$key] = array_map(function ($item) {
          return $item === 'CUSTOMER' ? $this->customerId : ($item === 'CONTACT' ? $this->createContact() : $item);
        }, $value);
      }
      elseif ($value === 'MEMBERSHIP') {
        $values[$key] = $this->createMembership($this->customerId);
      }
      elseif ($value === 'CONTRIBUTION') {
        $values[$key] = \Civi\Api4\Contribution::create(FALSE)
          ->addValue('contact_id', $this->customerId)
          ->addValue('financial_type_id:name', 'Donation')
          ->addValue('total_amount', 10)
          ->execute()
          ->single()['id'];
      }
    }
    return $values;
  }

  /**
   * Fields named in the warnings of this test (only those about order $id, if
   * given), sorted
   */
  private function getWarnedFields(?int $id = NULL): array {
    $prefix = $id ? "Webshop order $id:" : 'Webshop order ';
    $fields = [];
    foreach ($this->logCapture->records as $record) {
      if ($record['level'] === 'warning' && str_starts_with($record['message'], $prefix)) {
        $fields = array_merge($fields, array_keys($record['context']['webshoptools_errors']));
      }
    }
    return $this->sorted(array_unique($fields));
  }

  private function sorted(array $values): array {
    sort($values);
    return array_values($values);
  }

  /**
   * Validate the activity form
   *
   * @param int|null $id
   *   activity to update, NULL to add one
   * @param string $status
   *   status name
   * @param array $fields
   *   webshop fields by name
   * @param bool $withContact
   *   whether to submit a target contact
   */
  private function validateForm(?int $id, string $status, array $fields, bool $withContact): \Civi\Test\FormWrapper {
    $typeId = (int) \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_type_id', 'Webshop Order');
    $values = [
      'activity_type_id' => $typeId,
      'source_contact_id' => $this->userContactId,
      'target_contact_id' => $withContact ? (string) $this->customerId : '',
      'subject' => 'Entered subject',
      'activity_date_time' => date('Y-m-d H:i:s'),
      'status_id' => \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_status_id', $status),
      'priority_id' => \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'priority_id', 'Normal'),
      'hidden_custom' => 1,
      'allowRepeatConfigToSubmit' => 0,
    ];
    $rowId = $id ? $this->getCustomRowId($id) : -1;
    foreach ($fields as $name => $value) {
      $values['custom_' . $this->getFieldId($name) . '_' . $rowId] = $value;
    }
    $urlParameters = ['atype' => $typeId, 'cid' => $this->customerId];
    $urlParameters += $id ? ['action' => 'update', 'id' => $id] : ['action' => 'add'];
    return $this->getTestForm('CRM_Activity_Form_Activity', $values, $urlParameters)
      ->processForm(\Civi\Test\FormWrapper::VALIDATED);
  }

}
