<?php

/*
 *
 *      _    _ _
 *     / \  | | |_ __ _ _   _
 *    / _ \ | | __/ _` | | | |
 *   / ___ \| | || (_| | |_| |
 *  /_/   \_\_|\__\__,_|\__, |
 *                       |___/
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Original work by the PocketMine Team.
 * https://www.pocketmine.net/
 *
 * @author Altay Team
 * @link https://github.com/altayofficial
 */

declare(strict_types=1);

namespace altay\network\nethernet\discovery;

use altay\network\nethernet\DiscoveryCrypto;
use altay\network\nethernet\PacketSerializer;
use pocketmine\utils\BinaryDataException;

final class DiscoveryCodec{

	private const CHECKSUM_LENGTH = 32;
	/** Header bytes past the reliable flag, nothing reads them */
	private const HEADER_PADDING = 7;
	private const CIPHER_BLOCK_LENGTH = 16;
	/** The longest a payload is declared, by clients and BDS alike: a signal's longest behind its header */
	private const MAX_DECLARED_LENGTH = 1172;
	/**
	 * Discovery rides on a single datagram and the signalling messages in it are SDP sized, so
	 * anything past this was never ours. The checksum covers the plaintext and cannot be checked
	 * before decrypting, so the cheap length tests are all that keeps junk away from the cipher.
	 */
	private const MAX_CIPHERTEXT_LENGTH = 64 * 1024;
	/** How much of an unaccounted tail is worth putting in a log line */
	private const PREVIEW_LENGTH = 32;

	private function __construct(){

	}

	/**
	 * What is left of a payload the parser could not account for, in a form that fits in a log line.
	 * A protocol that grew a field shows up as readable text or a short run of bytes; something that
	 * was never ours does not.
	 */
	private static function preview(string $bytes) : string{
		$head = substr($bytes, 0, self::PREVIEW_LENGTH);
		$printable = preg_replace('/[^\x20-\x7e]/', ".", $head);

		return bin2hex($head) . " (\"" . $printable . "\")" . (strlen($bytes) > self::PREVIEW_LENGTH ? " ..." : "");
	}

	public static function marshal(DiscoveryPacket $packet, int $senderId) : string{
		$out = new PacketSerializer();
		self::writeFrame($out, $packet, $senderId);
		$payload = $out->getBuffer();
		return DiscoveryCrypto::checksum($payload) . DiscoveryCrypto::encrypt($payload);
	}

	/**
	 * Writes a packet with its length prefix and header. A reliable packet carries a whole message
	 * framed like this inside it, which is why it's split out of marshal().
	 *
	 * @internal
	 */
	public static function writeFrame(PacketSerializer $out, DiscoveryPacket $packet, int $senderId) : void{
		$body = new PacketSerializer();
		$body->putLShort($packet->getId());
		$body->putLLong($senderId);
		//retail sets this on everything it sends, reliable or not, and drops reliable packets without it
		$body->putByte(1);
		$body->put(str_repeat("\x00", self::HEADER_PADDING));
		$packet->encodePayload($body);
		$buffer = $body->getBuffer();
		//capped the way retail declares it, the whole payload follows anyway
		$out->putLShort(min(strlen($buffer) + 2, self::MAX_DECLARED_LENGTH));
		$out->put($buffer);
	}

	/**
	 * Reads what writeFrame() wrote. The packet runs to the end of the buffer, the declared length
	 * is not to be trusted.
	 *
	 * @internal
	 *
	 * @param int[]|null $allowedIds packet IDs that may appear here, null for any
	 *
	 * @return array{DiscoveryPacket, int} packet and sender network ID
	 *
	 * @throws BinaryDataException
	 * @throws \InvalidArgumentException
	 */
	public static function readFrame(PacketSerializer $in, ?array $allowedIds = null) : array{
		$in->getLShort(); //length prefix, counts itself and pretty unused
		$packetId = $in->getLShort();
		$senderId = $in->getLLong();
		$reliable = $in->getByte() !== 0;
		$in->get(self::HEADER_PADDING);
		if($allowedIds !== null && !in_array($packetId, $allowedIds, true)){
			throw new \InvalidArgumentException("packet ID $packetId is not allowed here");
		}
		$packet = match($packetId){
			DiscoveryRequestPacket::ID => new DiscoveryRequestPacket(),
			DiscoveryResponsePacket::ID => new DiscoveryResponsePacket(),
			DiscoveryMessagePacket::ID => new DiscoveryMessagePacket(),
			DiscoveryReliablePacket::ID => new DiscoveryReliablePacket(),
			DiscoveryAcknowledgementPacket::ID => new DiscoveryAcknowledgementPacket(),
			default => throw new \InvalidArgumentException("unknown packet ID $packetId")
		};
		if(!$reliable && ($packet instanceof DiscoveryReliablePacket || $packet instanceof DiscoveryAcknowledgementPacket)){
			throw new \InvalidArgumentException("packet $packetId needs the reliable flag and doesn't have it");
		}
		$packet->decodePayload($in);
		return [$packet, $senderId];
	}

	/**
	 * @param string|null $reason  set to what the datagram failed on, for a caller that wants to say
	 *                              so. Which check it is tells whether something is speaking a
	 *                              different protocol at this port or a peer's message did not
	 *                              survive the trip.
	 * @param string|null $payload set to the decrypted payload once there is one, so that a caller
	 *                              looking at a rejected datagram can see what it held
	 *
	 * @return array{DiscoveryPacket, int}|null packet and sender network ID, null if the datagram is not a valid discovery packet
	 *
	 * @phpstan-param-out string|null $reason
	 * @phpstan-param-out string|null $payload
	 */
	public static function unmarshal(string $bytes, ?string &$reason = null, ?string &$payload = null) : ?array{
		$reason = null;
		$payload = null;
		$ciphertextLength = strlen($bytes) - self::CHECKSUM_LENGTH;
		if($ciphertextLength <= 0){
			$reason = "shorter than the checksum it should start with";
			return null;
		}
		if($ciphertextLength % self::CIPHER_BLOCK_LENGTH !== 0){
			$reason = "the body is not a whole number of cipher blocks, so it was never encrypted with ours";
			return null;
		}
		if($ciphertextLength > self::MAX_CIPHERTEXT_LENGTH){
			$reason = "larger than any discovery message";
			return null;
		}
		$payload = DiscoveryCrypto::decrypt(substr($bytes, self::CHECKSUM_LENGTH));
		if($payload === null){
			$reason = "will not decrypt, which is what foreign traffic on this port looks like";
			return null;
		}
		if(!hash_equals(DiscoveryCrypto::checksum($payload), substr($bytes, 0, self::CHECKSUM_LENGTH))){
			$reason = "decrypted but the checksum does not match, so the sender signs differently";
			return null;
		}

		try{
			$in = new PacketSerializer($payload);
			[$packet, $senderId] = self::readFrame($in);
			if(!$in->feof()){
				$remaining = $in->getRemaining();
				$reason = "has " . strlen($remaining) . " bytes left over after packet " . $packet->getId() . ": " . self::preview($remaining);
				return null;
			}
		}catch(BinaryDataException | \InvalidArgumentException $e){
			$reason = "is malformed: " . $e->getMessage();
			return null;
		}
		return [$packet, $senderId];
	}
}
