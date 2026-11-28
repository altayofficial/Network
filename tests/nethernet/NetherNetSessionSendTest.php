<?php

declare(strict_types=1);

namespace altay\network\tests\nethernet;

use altay\network\nethernet\NetherNetSession;
use PHPUnit\Framework\TestCase;
use Webrtc\DataChannel\Enum\State;
use Webrtc\DataChannel\RTCDataChannel;
use Webrtc\Webrtc\RTCPeerConnection;
use function str_repeat;

/**
 * How much fits in one message is what the peer announced in its description, so the send path
 * must cope with whatever that was.
 */
final class NetherNetSessionSendTest extends TestCase{

	/** @var string[] */
	private array $closeReasons = [];
	/** @var string[] */
	private array $sent = [];

	private function openSession() : NetherNetSession{
		$this->closeReasons = [];
		$this->sent = [];

		$session = new NetherNetSession($this->createStub(RTCPeerConnection::class), 1, "127.0.0.1", 0, static function() : void{}, function(string $reason) : void{
			$this->closeReasons[] = $reason;
		}, static function() : void{});

		$channel = $this->createStub(RTCDataChannel::class);
		$channel->method("getLabel")->willReturn(NetherNetSession::RELIABLE_CHANNEL);
		$channel->method("isOrdered")->willReturn(true);
		$channel->method("getMaxRetransmits")->willReturn(null);
		$channel->method("getMaxPacketLifeTime")->willReturn(null);
		$channel->method("getProtocol")->willReturn("");
		$channel->method("getReadyState")->willReturn(State::Open);
		$channel->method("getBufferedAmount")->willReturn(0);
		$channel->method("send")->willReturnCallback(function(string $data) : void{
			$this->sent[] = $data;
		});
		self::assertTrue($session->bindChannel($channel));

		return $session;
	}

	public function testPacketIsSplitToFitThePeersMessageSize() : void{
		$session = $this->openSession();
		//one byte of every message is the segment counter, which leaves four for the packet
		$session->limitMessageSize(5);

		$session->sendPacket("abcdefghij");

		self::assertSame(["\x02abcd", "\x01efgh", "\x00ij"], $this->sent);
		self::assertSame([], $this->closeReasons);
		self::assertTrue($session->isConnected());
	}

	public function testPacketTooLargeForThePeersMessageSizeClosesTheSession() : void{
		$session = $this->openSession();
		//a single byte per message, so nothing longer than the 256 segments a packet may have fits
		$session->limitMessageSize(2);

		$session->sendPacket(str_repeat("a", 257));

		self::assertSame([], $this->sent);
		self::assertCount(1, $this->closeReasons);
		self::assertFalse($session->isConnected());
	}
}
