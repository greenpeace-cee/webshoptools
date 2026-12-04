<?php

namespace Civi\Webshoptools;

use Civi\Webshoptools\Test\WebshoptoolsTestCase;

/**
 * Contract tests: the calls other extensions make with webshop orders
 *
 * @group headless
 */
class ConsumersTest extends WebshoptoolsTestCase {

  /**
   * contract: CRM_Contract_Form_RapidCreate_AT::postProcess() creates a
   * T-shirt order for a new membership
   */
  public function testContractRapidCreate(): void {
    $contactId = $this->createContact();
    $membershipId = $this->createMembership($contactId);

    $webshopCustomFields = array_column(civicrm_api3('CustomField', 'get', ['custom_group_id' => 'webshop_information'])['values'], 'id', 'name');
    $params['target_contact_id'] = $contactId;
    $params['status_id'] = 'Scheduled';
    $params['activity_type_id'] = civicrm_api3('OptionValue', 'getvalue', [
      'option_group_id' => 'activity_type',
      'name' => 'webshop order',
      'return' => 'value',
    ]);
    $params['custom_' . $webshopCustomFields['order_type']] = '2';
    $params['custom_' . $webshopCustomFields['shirt_type']] = 'W';
    $params['custom_' . $webshopCustomFields['shirt_size']] = 'L';
    $params['custom_' . $webshopCustomFields['linked_membership']] = $membershipId;
    $labels = [];
    foreach (['order_type' => '2', 'shirt_size' => 'L', 'shirt_type' => 'W'] as $group => $value) {
      $labels[] = civicrm_api3('OptionValue', 'getvalue', ['option_group_id' => $group, 'value' => $value, 'return' => 'label']);
    }
    $this->assertSame([self::ORDER_TYPE_2, 'L', 'Damen'], $labels);
    $params['subject'] = "order type {$labels[0]} AND t-shirt type {$labels[2]} AND t-shirt size {$labels[1]} AND number of items 1";

    $id = (int) civicrm_api3('Activity', 'create', $params)['id'];

    $order = $this->getOrder($id);
    $this->assertSame(self::ORDER_TYPE_2 . ' Damen/L x', $order['subject']);
    $this->assertSame('Scheduled', $order['status']);
    $this->assertSame($membershipId, $order['linked_membership']);
    $this->assertFalse($order['order_exported']);
    $this->assertNull($order['order_exported_date']);
  }

  /**
   * fastactivity: CRM_Fastactivity_Form_Add::postProcess() formats custom data
   * with the arguments of an old CustomField::postProcess() signature, which
   * returns nothing. API3 Activity.create then formats the custom_N_<row id>
   * keys of the submitted values.
   */
  public function testFastactivityForm(): void {
    $since = time();
    $typeId = (int) \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_type_id', 'Webshop Order');
    $id = NULL;
    foreach (['Scheduled' => 1, 'Completed' => 3] as $status => $count) {
      $row = $id ? $this->getCustomRowId($id) : -1;
      $params = [
        'activity_type_id' => $typeId,
        'source_contact_id' => $this->userContactId,
        'subject' => 'Entered subject',
        'status_id' => \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_status_id', $status),
        'hidden_custom' => 1,
        'custom_' . $this->getFieldId('order_type') . '_' . $row => '1',
        'custom_' . $this->getFieldId('order_count') . '_' . $row => (string) $count,
        'custom_' . $this->getFieldId('order_exported') . '_' . $row => '0',
        'custom_' . $this->getFieldId('order_exported_date') . '_' . $row => '',
      ];
      if ($id) {
        $params['id'] = $id;
      }
      $customFields = \CRM_Core_BAO_CustomField::getFields('Activity', FALSE, FALSE, $typeId);
      $customFields = \CRM_Utils_Array::crmArrayMerge($customFields,
        \CRM_Core_BAO_CustomField::getFields('Activity', FALSE, FALSE, NULL, NULL, TRUE)
      );
      $params['custom'] = \CRM_Core_BAO_CustomField::postProcess($params, $customFields, $id, 'Activity');
      $this->assertSame([], $params['custom']);
      $id = (int) civicrm_api3('Activity', 'create', $params)['id'];

      $order = $this->getOrder($id);
      $this->assertSame(self::ORDER_TYPE_1 . "   {$count}x", $order['subject']);
    }
    $this->assertTrue($order['order_exported']);
    $this->assertDateIsRecent($order['order_exported_date'], $since);
  }

  private function createMembership(int $contactId): int {
    $organizationId = \Civi\Api4\Contact::create(FALSE)
      ->addValue('contact_type', 'Organization')
      ->addValue('organization_name', 'Greenpeace')
      ->execute()
      ->single()['id'];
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

}
