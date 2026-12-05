<?php

namespace Civi\Webshoptools;

use Civi\Webshoptools\Test\WebshoptoolsTestCase;

/**
 * Subject of "Webshop Order" activities
 *
 * @group headless
 */
class SubjectTest extends WebshoptoolsTestCase {

  public static function subjectProvider(): array {
    return [
      'all fields' => [
        ['order_type' => 1, 'shirt_type' => 'M', 'shirt_size' => 'S', 'order_count' => 1],
        self::ORDER_TYPE_1 . ' Herren/S 1x',
      ],
      'children\'s shirt' => [
        ['order_type' => 2, 'shirt_type' => 'C', 'shirt_size' => '3-4 (98-104cm)', 'order_count' => 3],
        self::ORDER_TYPE_2 . ' Kinder/3-4 (98-104cm) 3x',
      ],
      'no shirt size' => [
        ['order_type' => 1, 'shirt_type' => 'W', 'order_count' => 2],
        self::ORDER_TYPE_1 . ' Damen 2x',
      ],
      'no shirt type' => [
        ['order_type' => 1, 'shirt_size' => 'XL', 'order_count' => 2],
        self::ORDER_TYPE_1 . ' /XL 2x',
      ],
      'no shirt fields' => [
        ['order_type' => 1, 'order_count' => 1],
        self::ORDER_TYPE_1 . ' 1x',
      ],
      // the count's default
      'no order count' => [
        ['order_type' => 1, 'shirt_type' => 'M', 'shirt_size' => 'S'],
        self::ORDER_TYPE_1 . ' Herren/S 1x',
      ],
      'no fields' => [
        [],
        '1x',
      ],
      'empty count' => [
        ['order_type' => 1, 'order_count' => ''],
        self::ORDER_TYPE_1 . ' 1x',
      ],
      'subject is replaced' => [
        ['subject' => 'Custom subject', 'order_type' => 1, 'order_count' => 1],
        self::ORDER_TYPE_1 . ' 1x',
      ],
    ];
  }

  /**
   * @dataProvider subjectProvider
   */
  public function testSubjectOnCreateApi3(array $values, string $expected): void {
    $result = civicrm_api3('Activity', 'create', $this->toApi3Params($values + [
      'source_contact_id' => $this->userContactId,
      'activity_type_id' => 'Webshop Order',
    ]));
    $this->assertSame($expected, $result['values'][$result['id']]['subject']);
    $this->assertSame($expected, $this->getOrder($result['id'])['subject']);
  }

  /**
   * @dataProvider subjectProvider
   */
  public function testSubjectOnCreateApi4(array $values, string $expected): void {
    $id = $this->createOrderApi4($values);
    $this->assertSame($expected, $this->getOrder($id)['subject']);
  }

  public static function updateProvider(): array {
    return [
      'one field' => [['order_count' => 2], self::ORDER_TYPE_1 . ' Herren/S 2x'],
      'all fields' => [
        ['order_type' => 2, 'shirt_type' => 'W', 'shirt_size' => 'L', 'order_count' => 5],
        self::ORDER_TYPE_2 . ' Damen/L 5x',
      ],
      'subject only' => [['subject' => 'Custom subject'], self::ORDER_TYPE_1 . ' Herren/S 1x'],
      'status only' => [['status_id' => 'Cancelled'], self::ORDER_TYPE_1 . ' Herren/S 1x'],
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
    $this->updateOrderApi4($id, $values);
    $this->assertSame($expected, $this->getOrder($id)['subject']);
  }

  /**
   * After removing the shirt size, the subject has none
   */
  public function testClearedShirtSize(): void {
    $id = $this->createOrderApi3(['order_type' => 1, 'shirt_type' => 'M', 'shirt_size' => 'S', 'order_count' => 1]);
    $this->updateOrderApi3($id, ['shirt_size' => '']);
    $order = $this->getOrder($id);
    $this->assertNull($order['shirt_size']);
    $this->assertSame(self::ORDER_TYPE_1 . ' Herren 1x', $order['subject']);
  }

  /**
   * Values without an option value (e.g. a deleted order type) appear as is
   */
  public function testUnknownOptionValue(): void {
    $id = $this->createOrderApi4(['order_type' => 99, 'order_count' => 1]);
    $this->assertSame('99 1x', $this->getOrder($id)['subject']);
  }

  public function testDeletedOrderTypeOnUpdate(): void {
    $id = $this->createOrderApi3(['order_type' => 2, 'order_count' => 1]);
    \Civi\Api4\OptionValue::delete(FALSE)
      ->addWhere('option_group_id:name', '=', 'order_type')
      ->addWhere('value', '=', 2)
      ->execute();
    $this->updateOrderApi4($id, ['status_id' => 'Completed']);
    $order = $this->getOrder($id);
    $this->assertSame('Completed', $order['status']);
    $this->assertSame('2 1x', $order['subject']);
  }

  /**
   * An activity that becomes a webshop order is handled like one
   */
  public function testChangeToWebshopOrder(): void {
    $since = time();
    $result = civicrm_api3('Activity', 'create', [
      'source_contact_id' => $this->userContactId,
      'activity_type_id' => 'Meeting',
      'subject' => 'Meeting subject',
      'status_id' => 'Scheduled',
    ]);
    $this->updateOrderApi3($result['id'], [
      'activity_type_id' => 'Webshop Order',
      'status_id' => 'Completed',
      'order_type' => 1,
      'order_count' => 1,
    ]);
    $order = $this->getOrder($result['id']);
    $this->assertSame(self::ORDER_TYPE_1 . ' 1x', $order['subject']);
    $this->assertTrue($order['order_exported']);
    $this->assertDateIsRecent($order['order_exported_date'], $since);
  }

  /**
   * A webshop order that becomes another type is left alone
   */
  public function testChangeFromWebshopOrder(): void {
    $id = $this->createOrderApi3(['status_id' => 'Scheduled', 'order_type' => 1, 'order_count' => 1]);
    $this->updateOrderApi3($id, ['activity_type_id' => 'Meeting', 'status_id' => 'Completed', 'subject' => 'Meeting subject']);
    $order = $this->getOrder($id);
    $this->assertSame('Meeting subject', $order['subject']);
    $this->assertFalse($order['order_exported']);
    $this->assertNull($order['order_exported_date']);
  }

  /**
   * Other extensions' pre hooks (default priority -100) run first: values they
   * set for saving are used, others are not
   */
  public function testOtherPreHooks(): void {
    $listener = function (\Civi\Core\Event\PreEvent $event) {
      if ($event->entity === 'Activity') {
        $event->setValue('webshop_information.order_count', 7);
        // not saved by core
        $event->params['webshop_information.shirt_size'] = 'XL';
      }
    };
    \Civi::dispatcher()->addListener('hook_civicrm_pre', $listener, -100);
    try {
      $id = $this->createOrderApi3(['order_type' => 1, 'shirt_type' => 'M', 'shirt_size' => 'S', 'order_count' => 1]);
    }
    finally {
      \Civi::dispatcher()->removeListener('hook_civicrm_pre', $listener);
    }
    $order = $this->getOrder($id);
    $this->assertSame(7, $order['order_count']);
    $this->assertSame('S', $order['shirt_size']);
    $this->assertSame(self::ORDER_TYPE_1 . ' Herren/S 7x', $order['subject']);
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
