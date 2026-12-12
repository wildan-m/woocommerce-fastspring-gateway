<?php
/**
 * Download permission removal, recorded on the order double.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway\Tests\Support;

use Kernfield\FastSpringGateway\Orders\DownloadAccess;

final class FakeDownloadAccess implements DownloadAccess {

	/** @var list<array{order: int, product: int}> */
	public array $revoked = array();

	public function revoke( int $order_id, int $product_id ): int {
		$this->revoked[] = array(
			'order'   => $order_id,
			'product' => $product_id,
		);
		return 1;
	}
}
