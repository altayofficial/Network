<?php

declare(strict_types=1);

namespace altay\network\tests\nethernet\auth;

use altay\network\nethernet\auth\SdpFingerprints;
use PHPUnit\Framework\TestCase;
use Webrtc\SDP\SessionDescription;
use function json_decode;
use const JSON_THROW_ON_ERROR;

/**
 * The assertion signs some fingerprints and dtls trusts whatever the sdp parser read, so these two sets
 * have to be the same on every description.
 */
final class SdpFingerprintsTest extends TestCase{

	private const SESSION = "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\nt=0 0\r\n";
	private const MEDIA = "m=application 9 UDP/DTLS/SCTP webrtc-datachannel\r\n";

	private static function fingerprintLine(string $digest) : string{
		return "a=fingerprint:sha-256 $digest\r\n";
	}

	/**
	 * @return string[]
	 */
	private static function parsedDigests(string $sdp) : array{
		$digests = [];
		foreach(SessionDescription::decode($sdp)->getMedia() as $media){
			foreach($media->getDtls()->fingerprints as $fingerprint){
				$digests[] = $fingerprint->value;
			}
		}
		return $digests;
	}

	/**
	 * @return string[]
	 */
	private static function coveredDigests(string $sdp) : array{
		$payload = SdpFingerprints::canonicalPayload($sdp);
		self::assertNotNull($payload);
		$digests = [];
		foreach(json_decode($payload, true, flags: JSON_THROW_ON_ERROR)["fingerprint"] as $fingerprint){
			$digests[] = $fingerprint["digest"];
		}
		return $digests;
	}

	/**
	 * @return \Generator<string, array{string}>
	 */
	public static function descriptionProvider() : \Generator{
		yield "in the media section" => [self::SESSION . self::MEDIA . self::fingerprintLine("AA")];
		yield "at session level" => [self::SESSION . self::fingerprintLine("AA") . self::MEDIA];
		yield "at both levels" => [self::SESSION . self::fingerprintLine("AA") . self::MEDIA . self::fingerprintLine("BB")];
		yield "first line after a space" => [" " . self::fingerprintLine("AA") . self::SESSION . self::MEDIA . self::fingerprintLine("BB")];
		yield "first line after a tab" => ["\t" . self::fingerprintLine("AA") . self::SESSION . self::MEDIA . self::fingerprintLine("BB")];
		yield "first line after a NUL" => ["\0" . self::fingerprintLine("AA") . self::SESSION . self::MEDIA . self::fingerprintLine("BB")];
		yield "first line after a vertical tab" => ["\x0b" . self::fingerprintLine("AA") . self::SESSION . self::MEDIA . self::fingerprintLine("BB")];
		yield "after a bare LF" => [self::SESSION . "a=tool:x\n" . self::fingerprintLine("AA") . self::MEDIA . self::fingerprintLine("BB")];
		yield "after a bare CR" => [self::SESSION . "a=tool:x\r" . self::fingerprintLine("AA") . self::MEDIA . self::fingerprintLine("BB")];
		yield "trailing blank space" => [self::SESSION . self::MEDIA . "a=fingerprint:sha-256 AA\r\n \t\r\n"];
	}

	/**
	 * @dataProvider descriptionProvider
	 */
	public function testSignatureCoversExactlyTheFingerprintsTheParserReads(string $sdp) : void{
		self::assertSame(self::parsedDigests($sdp), self::coveredDigests($sdp));
	}

	public function testDescriptionWithoutFingerprintHasNoPayload() : void{
		self::assertNull(SdpFingerprints::canonicalPayload(self::SESSION . self::MEDIA));
		//not a fingerprint for the parser either, the attribute name runs up to the first colon
		self::assertNull(SdpFingerprints::canonicalPayload(self::SESSION . self::MEDIA . "a=fingerprints:sha-256 AA\r\n"));
	}
}
