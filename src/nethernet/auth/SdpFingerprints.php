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

namespace altay\network\nethernet\auth;

final class SdpFingerprints{

	private function __construct(){

	}

	/**
	 * Builds the canonical JSON payload covering the DTLS fingerprints of an SDP,
	 * matching the format vanilla signs in the identity assertion.
	 *
	 * Lines are found exactly the way the sdp parser finds them (trim, split on CRLF, attribute name up
	 * to the first colon). A line the parser reads and this misses gets trusted by dtls unsigned.
	 *
	 * Returns null if the SDP has no fingerprints, or if any of its fingerprint lines isn't exactly
	 * "<algorithm> <digest>".
	 */
	public static function canonicalPayload(string $sdp) : ?string{
		$parts = [];
		//yeah, the parser trims first, so " a=fingerprint:..." at offset 0 is a real line to it
		foreach(explode("\r\n", trim($sdp)) as $line){
			if(!str_starts_with($line, "a=")){
				continue;
			}
			$attribute = explode(":", substr($line, 2), 2);
			if($attribute[0] !== "fingerprint"){
				continue;
			}
			//the parser might still take a malformed line, so one of them rejects the whole thing
			if(preg_match('/^(\S+) (\S+)\z/', $attribute[1] ?? "", $match) !== 1){
				return null;
			}
			$parts[] = '{"algorithm":' . json_encode($match[1]) . ',"digest":' . json_encode($match[2]) . '}';
		}
		if($parts === []){
			return null;
		}
		return '{"fingerprint":[' . implode(",", $parts) . ']}';
	}
}
