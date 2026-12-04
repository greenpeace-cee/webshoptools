<?php

namespace Civi\Webshoptools;

use Civi\Core\Attribute\CiviEventListener;
use Civi\Core\Event\PreEvent;

/**
 * Fills in the subject and the export fields of "Webshop Order" activities
 */
class WebshopOrderSubscriber {

  #[CiviEventListener(event: 'hook_civicrm_pre')]
  public function onPre(PreEvent $event): void {
    if ($event->entity !== 'Activity' || !in_array($event->action, ['create', 'edit'], TRUE)) {
      return;
    }
    $order = WebshopOrder::fromPreEvent($event);
    if (!$order) {
      return;
    }
    $order->fill();
    foreach ($order->getFilled() as $field => $value) {
      $event->setValue("webshop_information.$field", $value);
    }
    $event->params['subject'] = $order->getSubject();
  }

}
