<?php

declare(strict_types=1);

namespace altay\network\tests\nethernet\auth;

use altay\network\nethernet\auth\ClientIdentityAssertion;
use altay\network\nethernet\auth\IdentityException;
use altay\network\nethernet\auth\JwsEs384;
use altay\network\nethernet\auth\ServerIdentity;
use altay\network\nethernet\auth\TokenTrust;
use altay\network\nethernet\auth\SdpFingerprints;
use PHPUnit\Framework\TestCase;

final class IdentityTest extends TestCase{

	private const AUTH_ISSUER = "https://authorization.franchise.minecraft-services.net/";

	private const SDP_TEMPLATE = "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\nt=0 0\r\na=fingerprint:sha-256 %s\r\nm=application 9 UDP/DTLS/SCTP webrtc-datachannel\r\n";

	private \OpenSSLAsymmetricKey $clientKey;
	private string $clientPublicKey;

	protected function setUp() : void{
		$this->clientKey = openssl_pkey_new(["private_key_type" => OPENSSL_KEYTYPE_EC, "curve_name" => "secp384r1"]);
		$pem = openssl_pkey_get_details($this->clientKey)["key"];
		$this->clientPublicKey = str_replace(["-----BEGIN PUBLIC KEY-----", "-----END PUBLIC KEY-----", "\n", "\r"], "", $pem);
	}

	private function sdp(string $fingerprint) : string{
		return sprintf(self::SDP_TEMPLATE, $fingerprint);
	}

	private function fingerprint(string $seed) : string{
		return strtoupper(implode(":", str_split(hash("sha256", $seed), 2)));
	}

	/**
	 * @return array<string, string>
	 */
	private function clientJwk() : array{
		$ec = openssl_pkey_get_details($this->clientKey)["ec"];
		return [
			"kty" => "EC",
			"crv" => "P-384",
			"x" => JwsEs384::base64UrlEncode(str_pad($ec["x"], 48, "\x00", STR_PAD_LEFT)),
			"y" => JwsEs384::base64UrlEncode(str_pad($ec["y"], 48, "\x00", STR_PAD_LEFT))
		];
	}

	/**
	 * @param array<string, mixed>|null $idp
	 * @param array<string, mixed> $extraClaims claims to add to the token; a null value leaves one out
	 */
	private function buildClientOffer(string $fingerprint, ?int $exp = null, ?array $idp = ["domain" => "test", "protocol" => "default"], mixed $cpk = null, ?\OpenSSLAsymmetricKey $tokenKey = null, string $algorithm = "ES384", array $extraClaims = []) : string{
		$b64u = fn(string $d) => JwsEs384::base64UrlEncode($d);
		$header = $b64u(json_encode(["alg" => "ES384"]));
		$tokenHeader = $b64u(json_encode(["alg" => $algorithm]));
		$claimValues = ["cpk" => $cpk ?? $this->clientPublicKey, "exp" => $exp ?? time() + 300];
		foreach($extraClaims as $name => $value){
			if($value === null){
				unset($claimValues[$name]);
			}else{
				$claimValues[$name] = $value;
			}
		}
		$claims = $b64u(json_encode($claimValues));
		$token = "$tokenHeader.$claims." . $b64u(JwsEs384::sign("$tokenHeader.$claims", $tokenKey ?? $this->clientKey));

		$sdp = $this->sdp($fingerprint);
		$payload = SdpFingerprints::canonicalPayload($sdp);
		$fpJws = "$header.." . $b64u(JwsEs384::sign("$header." . $b64u($payload), $this->clientKey));

		$data = ["assertion" => json_encode(["fingerprints" => $fpJws, "token" => $token])];
		if($idp !== null){
			$data["idp"] = $idp;
		}
		return $sdp . "a=identity:" . base64_encode(json_encode($data)) . "\r\n";
	}

	public function testValidAssertionVerifies() : void{
		$fp = $this->fingerprint("cert");
		$offer = $this->buildClientOffer($fp);
		$assertion = ClientIdentityAssertion::fromSdp($offer);
		self::assertNotNull($assertion);
		$assertion->verify($offer);
		self::assertSame($this->clientPublicKey, $assertion->getPublicKeyBase64());
	}

	public function testTamperedFingerprintRejected() : void{
		$offer = $this->buildClientOffer($this->fingerprint("cert"));
		$tampered = str_replace($this->fingerprint("cert"), $this->fingerprint("evil"), $offer);
		$assertion = ClientIdentityAssertion::fromSdp($tampered);
		self::assertNotNull($assertion);
		$this->expectException(IdentityException::class);
		$assertion->verify($tampered);
	}

	public function testExtraFingerprintWithTrailingWordRejected() : void{
		$offer = $this->buildClientOffer($this->fingerprint("cert"));
		//the sdp parser would read this one as a plain sha-256 fingerprint, so it can't go unsigned
		$offer .= "a=fingerprint:sha-256 " . $this->fingerprint("evil") . " x\r\n";
		$assertion = ClientIdentityAssertion::fromSdp($offer);
		self::assertNotNull($assertion);
		$this->expectException(IdentityException::class);
		$assertion->verify($offer);
	}

	public function testExtraFingerprintOnAFirstLineSetApartByWhitespaceRejected() : void{
		$offer = $this->buildClientOffer($this->fingerprint("cert"));
		//the sdp parser trims the description first, so to it this is a fingerprint line like any other
		$offer = " a=fingerprint:sha-256 " . $this->fingerprint("evil") . "\r\n" . $offer;
		$assertion = ClientIdentityAssertion::fromSdp($offer);
		self::assertNotNull($assertion);
		$this->expectException(IdentityException::class);
		$assertion->verify($offer);
	}

	public function testMalformedFingerprintLineHasNoCanonicalPayload() : void{
		$fp = $this->fingerprint("cert");
		self::assertNotNull(SdpFingerprints::canonicalPayload($this->sdp($fp)));
		self::assertNull(SdpFingerprints::canonicalPayload($this->sdp("$fp x")));
		self::assertNull(SdpFingerprints::canonicalPayload("a=fingerprint: sha-256 $fp\r\n"));
		self::assertNull(SdpFingerprints::canonicalPayload("a=fingerprint:sha-256\t$fp\r\n"));
	}

	public function testExpiredTokenRejected() : void{
		$this->expectException(IdentityException::class);
		ClientIdentityAssertion::fromSdp($this->buildClientOffer($this->fingerprint("cert"), time() - 10));
	}

	public function testMissingIdentityReturnsNull() : void{
		self::assertNull(ClientIdentityAssertion::fromSdp($this->sdp($this->fingerprint("cert"))));
	}

	public function testJwkPublicKeyIsAcceptedAndMatchesTheStringForm() : void{
		$fp = $this->fingerprint("cert");
		$offer = $this->buildClientOffer($fp, null, ["domain" => "test", "protocol" => "default"], $this->clientJwk());

		$assertion = ClientIdentityAssertion::fromSdp($offer);
		self::assertNotNull($assertion);
		self::assertSame($this->clientPublicKey, $assertion->getPublicKeyBase64());
		$assertion->verify($offer);
	}

	public function testJwkWithUnsupportedCurveRejected() : void{
		$jwk = $this->clientJwk();
		$jwk["crv"] = "P-192";

		$this->expectException(IdentityException::class);
		ClientIdentityAssertion::fromSdp($this->buildClientOffer($this->fingerprint("cert"), null, ["domain" => "test", "protocol" => "default"], $jwk));
	}

	public function testJwkWithNonEcKeyTypeRejected() : void{
		$jwk = $this->clientJwk();
		$jwk["kty"] = "RSA";

		$this->expectException(IdentityException::class);
		ClientIdentityAssertion::fromSdp($this->buildClientOffer($this->fingerprint("cert"), null, ["domain" => "test", "protocol" => "default"], $jwk));
	}

	public function testMissingIdentityProviderRejected() : void{
		$this->expectException(IdentityException::class);
		ClientIdentityAssertion::fromSdp($this->buildClientOffer($this->fingerprint("cert"), null, null));
	}

	public function testUnsupportedIdentityProviderProtocolRejected() : void{
		$this->expectException(IdentityException::class);
		ClientIdentityAssertion::fromSdp($this->buildClientOffer($this->fingerprint("cert"), null, ["domain" => "test", "protocol" => "custom"]));
	}

	public function testEmptyIdentityProviderDomainRejected() : void{
		$this->expectException(IdentityException::class);
		ClientIdentityAssertion::fromSdp($this->buildClientOffer($this->fingerprint("cert"), null, ["domain" => "", "protocol" => "default"]));
	}

	public function testTokenSignedByAnotherKeyRejected() : void{
		$other = openssl_pkey_new(["private_key_type" => OPENSSL_KEYTYPE_EC, "curve_name" => "secp384r1"]);

		$this->expectException(IdentityException::class);
		ClientIdentityAssertion::fromSdp($this->buildClientOffer($this->fingerprint("cert"), null, ["domain" => "test", "protocol" => "default"], null, $other));
	}

	public function testUnsupportedTokenAlgorithmRejected() : void{
		$this->expectException(IdentityException::class);
		ClientIdentityAssertion::fromSdp($this->buildClientOffer($this->fingerprint("cert"), null, ["domain" => "test", "protocol" => "default"], null, null, "HS256"));
	}

	public function testIssuedTokenSignatureIsLeftToTheLoginLayer() : void{
		//an RS256 token comes from Minecraft's authorization service, so its signature cannot be
		//checked here - only the fingerprint assertion binds it to this connection
		$other = openssl_pkey_new(["private_key_type" => OPENSSL_KEYTYPE_EC, "curve_name" => "secp384r1"]);
		$offer = $this->buildClientOffer($this->fingerprint("cert"), null, ["domain" => "test", "protocol" => "default"], null, $other, "RS256");

		$assertion = ClientIdentityAssertion::fromSdp($offer);
		self::assertNotNull($assertion);
		$assertion->verify($offer);
	}

	/**
	 * @param array<string, mixed> $extraClaims
	 */
	private function issuedOffer(array $extraClaims = ["iss" => self::AUTH_ISSUER]) : string{
		return $this->buildClientOffer($this->fingerprint("cert"), null, ["domain" => "test", "protocol" => "default"], null, null, "RS256", $extraClaims);
	}

	public function testMinecraftAuthAcceptsATokenTheServiceIssued() : void{
		$offer = $this->issuedOffer();
		$assertion = ClientIdentityAssertion::fromSdp($offer, TokenTrust::MINECRAFT_AUTH);

		self::assertNotNull($assertion);
		$assertion->verify($offer);
	}

	public function testMinecraftAuthAcceptsTheIssuerWithoutItsTrailingSlash() : void{
		self::assertNotNull(ClientIdentityAssertion::fromSdp(
			$this->issuedOffer(["iss" => rtrim(self::AUTH_ISSUER, "/")]),
			TokenTrust::MINECRAFT_AUTH
		));
	}

	public function testMinecraftAuthRejectsATokenThePeerSignedItself() : void{
		$this->expectException(IdentityException::class);
		ClientIdentityAssertion::fromSdp($this->buildClientOffer($this->fingerprint("cert")), TokenTrust::MINECRAFT_AUTH);
	}

	public function testMinecraftAuthRejectsAnotherIssuer() : void{
		$this->expectException(IdentityException::class);
		ClientIdentityAssertion::fromSdp($this->issuedOffer(["iss" => "https://example.com/"]), TokenTrust::MINECRAFT_AUTH);
	}

	public function testMinecraftAuthRejectsATokenWithNoIssuer() : void{
		$this->expectException(IdentityException::class);
		ClientIdentityAssertion::fromSdp($this->issuedOffer([]), TokenTrust::MINECRAFT_AUTH);
	}

	public function testMinecraftAuthRejectsATokenThatNeverExpires() : void{
		$this->expectException(IdentityException::class);
		ClientIdentityAssertion::fromSdp($this->issuedOffer(["iss" => self::AUTH_ISSUER, "exp" => null]), TokenTrust::MINECRAFT_AUTH);
	}

	public function testAnyTakesATokenThePeerSignedItself() : void{
		self::assertNotNull(ClientIdentityAssertion::fromSdp($this->buildClientOffer($this->fingerprint("cert")), TokenTrust::ANY));
	}

	public function testServerIdentityRoundTrip() : void{
		$server = ServerIdentity::generate();
		$answer = $this->sdp($this->fingerprint("servercert"));
		$attribute = $server->createIdentityAttribute($answer);
		self::assertNotNull($attribute);
		$answerWith = str_replace("m=", "a=identity:$attribute\r\nm=", $answer);
		$assertion = ClientIdentityAssertion::fromSdp($answerWith);
		self::assertNotNull($assertion);
		$assertion->verify($answerWith);
		self::assertSame($server->getPublicKeyBase64(), $assertion->getPublicKeyBase64());
	}
}
