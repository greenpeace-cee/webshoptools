<?php

namespace Civi\Webshoptools;

use Civi\Test\FormTrait;
use Civi\Webshoptools\Test\WebshoptoolsTestCase;

/**
 * Webshop orders created and edited with core's activity form, which submits
 * all custom fields
 *
 * @group headless
 */
class ActivityFormTest extends WebshoptoolsTestCase {

  use FormTrait;

  /**
   * @var int
   */
  private $targetContactId;

  /**
   * Request globals before the test: FormWrapper changes them
   *
   * @var array
   */
  private $globals;

  protected function setUp(): void {
    parent::setUp();
    $this->globals = [$_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD'] ?? NULL];
    $this->targetContactId = $this->createContact(['first_name' => 'Webshop', 'last_name' => 'Customer']);
  }

  protected function tearDown(): void {
    [$_GET, $_POST, $_REQUEST, $method] = $this->globals;
    if ($method === NULL) {
      unset($_SERVER['REQUEST_METHOD']);
    }
    else {
      $_SERVER['REQUEST_METHOD'] = $method;
    }
    parent::tearDown();
  }

  public function testCreateAndComplete(): void {
    $since = time();
    $this->submitForm(NULL, 'Scheduled', [
      'order_type' => 1,
      'shirt_type' => 'M',
      'shirt_size' => 'S',
      'order_count' => 1,
      'order_exported' => 0,
      'order_exported_date' => '',
    ]);
    $id = $this->getLatestOrderId();
    $order = $this->getOrder($id);
    $this->assertSame(self::ORDER_TYPE_1 . ' Herren/S 1x', $order['subject']);
    $this->assertFalse($order['order_exported']);
    $this->assertNull($order['order_exported_date']);

    // the form submits every field, including order_exported = 0 and the empty date
    $this->submitForm($id, 'Completed', [
      'order_type' => 1,
      'shirt_type' => 'M',
      'shirt_size' => 'M',
      'order_count' => 2,
      'order_exported' => 0,
      'order_exported_date' => '',
    ]);
    $order = $this->getOrder($id);
    $this->assertSame('Completed', $order['status']);
    $this->assertSame(self::ORDER_TYPE_1 . ' Herren/M 2x', $order['subject']);
    $this->assertTrue($order['order_exported']);
    $this->assertDateIsRecent($order['order_exported_date'], $since);
  }

  public function testCreateCompleted(): void {
    $since = time();
    $this->submitForm(NULL, 'Completed', [
      'order_type' => 2,
      'order_count' => 1,
      'order_exported' => 0,
      'order_exported_date' => '',
    ]);
    $order = $this->getOrder($this->getLatestOrderId());
    $this->assertSame(self::ORDER_TYPE_2 . ' 1x', $order['subject']);
    $this->assertTrue($order['order_exported']);
    $this->assertDateIsRecent($order['order_exported_date'], $since);
  }

  /**
   * Submit the activity form
   *
   * @param int|null $id
   *   activity to update, NULL to add one
   * @param string $status
   *   status name
   * @param array $fields
   *   webshop fields by name
   */
  private function submitForm(?int $id, string $status, array $fields): void {
    $typeId = (int) \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_type_id', 'Webshop Order');
    $values = [
      'activity_type_id' => $typeId,
      'source_contact_id' => $this->userContactId,
      'target_contact_id' => (string) $this->targetContactId,
      'subject' => 'Entered subject',
      'activity_date_time' => date('Y-m-d H:i:s'),
      'status_id' => \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_status_id', $status),
      'priority_id' => \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'priority_id', 'Normal'),
      'hidden_custom' => 1,
      // hidden field of the "repeat" section
      'allowRepeatConfigToSubmit' => 0,
    ];
    $rowId = $id ? $this->getCustomRowId($id) : -1;
    foreach ($fields as $name => $value) {
      $values['custom_' . $this->getFieldId($name) . '_' . $rowId] = $value;
    }
    $urlParameters = ['atype' => $typeId, 'cid' => $this->targetContactId];
    $urlParameters += $id ? ['action' => 'update', 'id' => $id] : ['action' => 'add'];
    $form = $this->getTestForm('CRM_Activity_Form_Activity', $values, $urlParameters)->processForm();
    $this->assertSame([], $form->getValidationOutput());
  }

  private function getLatestOrderId(): int {
    return \Civi\Api4\Activity::get(FALSE)
      ->addSelect('id')
      ->addWhere('activity_type_id:name', '=', 'Webshop Order')
      ->addOrderBy('id', 'DESC')
      ->setLimit(1)
      ->execute()
      ->single()['id'];
  }

}
