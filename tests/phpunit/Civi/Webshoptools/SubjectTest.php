<?php

namespace Civi\Webshoptools;

use Civi\Webshoptools\Test\WebshoptoolsTestCase;

/**
 * Subject of "Webshop Order" activities
 *
 * @group headless
 */
class SubjectTest extends WebshoptoolsTestCase {

  public function subjectProvider(): array {
    return [
      'all fields' => [
        ['order_type' => 1, 'shirt_type' => 'M', 'shirt_size' => 'S', 'order_count' => 1],
        self::ORDER_TYPE_1 . ' Herren/S 1x',
      ],
      'size label differs from value' => [
        ['order_type' => 2, 'shirt_type' => 'C', 'shirt_size' => '3-4 (98-104cm)', 'order_count' => 3],
        self::ORDER_TYPE_2 . ' Kinder/3-4 (98-104cm) 3x',
      ],
      'no shirt size' => [
        ['order_type' => 1, 'shirt_type' => 'W', 'order_count' => 2],
        self::ORDER_TYPE_1 . ' Damen  2x',
      ],
      'no shirt type' => [
        ['order_type' => 1, 'shirt_size' => 'XL', 'order_count' => 2],
        self::ORDER_TYPE_1 . ' /XL 2x',
      ],
      'no shirt fields' => [
        ['order_type' => 1, 'order_count' => 1],
        self::ORDER_TYPE_1 . '   1x',
      ],
      'no order count' => [
        ['order_type' => 1, 'shirt_type' => 'M', 'shirt_size' => 'S'],
        self::ORDER_TYPE_1 . ' Herren/S x',
      ],
      'no fields' => [
        [],
        'x',
      ],
      'subject is replaced' => [
        ['subject' => 'Custom subject', 'order_type' => 1, 'order_count' => 1],
        self::ORDER_TYPE_1 . '   1x',
      ],
    ];
  }

  /**
   * @dataProvider subjectProvider
   */
  public function testSubjectOnCreateApi3(array $values, string $expected): void {
    $id = $this->createOrderApi3($values);
    $this->assertSame($expected, $this->getOrder($id)['subject']);
  }

  /**
   * @dataProvider subjectProvider
   */
  public function testSubjectOnCreateApi4(array $values, string $expected): void {
    $id = $this->createOrderApi4($values);
    $this->assertSame($expected, $this->getOrder($id)['subject']);
  }

  /**
   * The API3 result contains the generated subject
   */
  public function testApi3ResultHasSubject(): void {
    $result = civicrm_api3('Activity', 'create', $this->toApi3Params([
      'source_contact_id' => $this->userContactId,
      'activity_type_id' => 'Webshop Order',
      'order_type' => 1,
      'order_count' => 1,
    ]));
    $this->assertSame(self::ORDER_TYPE_1 . '   1x', $result['values'][$result['id']]['subject']);
  }

  public function updateProvider(): array {
    return [
      'one field' => [['order_count' => 2], self::ORDER_TYPE_1 . ' Herren/S 2x'],
      'all fields' => [
        ['order_type' => 2, 'shirt_type' => 'W', 'shirt_size' => 'L', 'order_count' => 5],
        self::ORDER_TYPE_2 . ' Damen/L 5x',
      ],
      'no webshop fields' => [['details' => 'Note'], self::ORDER_TYPE_1 . ' Herren/S 1x'],
      'subject only' => [['subject' => 'Custom subject'], self::ORDER_TYPE_1 . ' Herren/S 1x'],
      'status only' => [['status_id' => 'Completed'], self::ORDER_TYPE_1 . ' Herren/S 1x'],
    ];
  }

  /**
   * @dataProvider updateProvider
   */
  public function testSubjectOnUpdateApi3(array $values, string $expected): void {
    $id = $this->createOrderApi3(['order_type' => 1, 'shirt_type' => 'M', 'shirt_size' => 'S', 'order_count' => 1]);
    $this->updateOrderApi3($id, $values);
    $this->assertSame($expected, $this->getOrder($id)['subject']);
  }

  /**
   * @dataProvider updateProvider
   */
  public function testSubjectOnUpdateApi4(array $values, string $expected): void {
    $id = $this->createOrderApi4(['order_type' => 1, 'shirt_type' => 'M', 'shirt_size' => 'S', 'order_count' => 1]);
    if (isset($values['status_id'])) {
      $values = ['status_id:name' => $values['status_id']];
    }
    $this->updateOrderApi4($id, $values);
    $this->assertSame($expected, $this->getOrder($id)['subject']);
  }

  /**
   * After removing the shirt size, the separator still depends on the old size
   */
  public function testClearedShirtSize(): void {
    $id = $this->createOrderApi3(['order_type' => 1, 'shirt_type' => 'M', 'shirt_size' => 'S', 'order_count' => 1]);
    $this->updateOrderApi3($id, ['shirt_size' => '']);
    $order = $this->getOrder($id);
    $this->assertSame('', $order['shirt_size']);
    $this->assertSame(self::ORDER_TYPE_1 . ' Herren/ 1x', $order['subject']);
  }

  /**
   * Values without an option value (e.g. a deleted order type) appear as is
   */
  public function testUnknownOptionValue(): void {
    $id = $this->createOrderApi4(['order_type' => 99, 'order_count' => 1]);
    $this->assertSame('99   1x', $this->getOrder($id)['subject']);
  }

  public function testDeletedOrderTypeOnUpdate(): void {
    $id = $this->createOrderApi3(['order_type' => 2, 'order_count' => 1]);
    \Civi\Api4\OptionValue::delete(FALSE)
      ->addWhere('option_group_id:name', '=', 'order_type')
      ->addWhere('value', '=', 2)
      ->execute();
    $this->updateOrderApi4($id, ['status_id:name' => 'Completed']);
    $order = $this->getOrder($id);
    $this->assertSame('Completed', $order['status']);
    $this->assertSame('2   1x', $order['subject']);
  }

  public function testOtherActivityTypesAreUnchanged(): void {
    $result = civicrm_api3('Activity', 'create', [
      'source_contact_id' => $this->userContactId,
      'activity_type_id' => 'Meeting',
      'subject' => 'Meeting subject',
      'status_id' => 'Completed',
    ]);
    civicrm_api3('Activity', 'create', ['id' => $result['id'], 'subject' => 'New subject']);
    $this->assertSame('New subject', $this->getOrder($result['id'])['subject']);
  }

}
