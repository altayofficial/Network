<?php

declare(strict_types=1);

namespace altay\network\tests\nethernet;

use altay\network\nethernet\CallbackSignalSink;
use altay\network\nethernet\NetherNetTransport;
use altay\network\nethernet\ServerData;
use altay\network\nethernet\Signal;
use altay\network\nethernet\types\SignalErrorCode;
use PHPUnit\Framework\TestCase;

final class NegotiationTableTest extends TestCase{

	private const PORT = 17571;
	private const NETWORK = 334;

	private ?NetherNetTransport $transport = null;

	/** @var array<string, list<Signal>> */
	private array $errors = [];

	protected function setUp() : void{
		$this->errors = [];
		$this->transport = new NetherNetTransport(
			new SilentLogger(),
			self::NETWORK,
			new ServerData("Altay", levelName: "World"),
			"127.0.0.1",
			self::PORT
		);
		$this->transport->setNegotiationLimits(4, 3);
		$this->transport->start(new IgnoringListener());
	}

	protected function tearDown() : void{
		$this->transport?->shutdown();
	}

	private function offer(string $connectionId, string $address, ?bool $requireIdentity = null) : void{
		$sdp = "v=0\r\n" .
			"o=- 1 2 IN IP4 127.0.0.1\r\n" .
			"s=-\r\nt=0 0\r\n" .
			"a=ice-ufrag:abcd\r\na=ice-pwd:0123456789abcdef0123\r\n" .
			"a=fingerprint:sha-256 " . strtoupper(implode(":", str_split(hash("sha256", "cert"), 2))) . "\r\n" .
			"a=setup:actpass\r\n" .
			"m=application 9 UDP/DTLS/SCTP webrtc-datachannel\r\n" .
			"a=sctp-port:5000\r\n" .
			"a=candidate:1 1 udp 2130706431 192.0.2.1 40000 typ host\r\n";
		$sink = new CallbackSignalSink(function(Signal $signal) use ($connectionId) : void{
			if($signal->type === Signal::TYPE_ERROR){
				$this->errors[$connectionId][] = $signal;
			}
		});
		$this->transport?->acceptOffer(new Signal(Signal::TYPE_OFFER, $connectionId, $sdp), 999, $address, 19132, $sink, $requireIdentity);
	}

	public function testAnotherAddressTakesTheOldestPlaceOfTheOneHoldingTheMost() : void{
		$this->offer("a1", "198.51.100.1");
		$this->offer("a2", "198.51.100.1");
		$this->offer("a3", "198.51.100.1");
		$this->offer("b1", "198.51.100.2");
		self::assertSame([], $this->errors);

		$this->offer("c1", "198.51.100.3");

		self::assertSame(["a1"], array_keys($this->errors));
		self::assertSame((string) SignalErrorCode::FAILED_TO_CREATE_PEER_CONNECTION->value, $this->errors["a1"][0]->data);
	}

	public function testAnAddressIsRefusedOnceTheBusiestHoldsOnlyOneMoreThanIt() : void{
		$this->offer("a1", "198.51.100.1");
		$this->offer("a2", "198.51.100.1");
		$this->offer("b1", "198.51.100.2");
		$this->offer("b2", "198.51.100.2");
		$this->offer("c1", "198.51.100.3");
		self::assertSame(["a1"], array_keys($this->errors));

		$this->offer("c2", "198.51.100.3");

		self::assertSame(["a1", "c2"], array_keys($this->errors));
	}

	public function testAnOfferThatIsRefusedTakesNoPlace() : void{
		$this->offer("a1", "198.51.100.1");
		$this->offer("a2", "198.51.100.1");
		$this->offer("a3", "198.51.100.1");
		$this->offer("b1", "198.51.100.2");

		//no identity assertion while one is required, so this gets refused after the table checks
		$this->offer("c1", "198.51.100.3", requireIdentity: true);

		self::assertSame(["c1"], array_keys($this->errors));
		self::assertSame((string) SignalErrorCode::IDENTITY_NOT_ALLOWED->value, $this->errors["c1"][0]->data);
	}

	public function testNothingIsTakenWhenEveryAddressHoldsOnePlace() : void{
		$this->offer("a1", "198.51.100.1");
		$this->offer("b1", "198.51.100.2");
		$this->offer("c1", "198.51.100.3");
		$this->offer("d1", "198.51.100.4");

		$this->offer("e1", "198.51.100.5");

		self::assertSame(["e1"], array_keys($this->errors));
		self::assertSame((string) SignalErrorCode::FAILED_TO_CREATE_PEER_CONNECTION->value, $this->errors["e1"][0]->data);
	}
}
