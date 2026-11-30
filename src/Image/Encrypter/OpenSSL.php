<?php

declare(strict_types=1);

namespace ON\Image\Encrypter;

use InvalidArgumentException;
use JsonException;
use ON\Image\ImageRequest;

class OpenSSL implements EncrypterInterface
{
	private const VERSION = "\x02";
	private const NONCE_LENGTH = 12;
	private const TAG_LENGTH = 16;

	protected ?array $configuration = null;
	protected string $key;
	protected string $cipher = 'aes-256-gcm';
	protected ?array $options = null;

	private string $encryptionKey;
	private string $ivKey;

	public function __construct(string $key, ?array $options = null)
	{
		if (trim($key) === '') {
			throw new InvalidArgumentException('OpenSSL encrypter requires a non-empty signing key.');
		}

		$this->key = $key;
		$this->options = $options;
		$this->encryptionKey = hash_hmac('sha256', 'overnight:image:enc:v2', $key, true);
		$this->ivKey = hash_hmac('sha256', 'overnight:image:iv:v2', $key, true);
	}

	public function decrypt(string $token): ?ImageRequest
	{
		if ($token === '') {
			return null;
		}

		$normalized = strtr($token, '-_', '+/');
		$remainder = strlen($normalized) % 4;
		if ($remainder !== 0) {
			$normalized .= str_repeat('=', 4 - $remainder);
		}

		$decoded = base64_decode($normalized, true);
		if ($decoded === false) {
			return null;
		}

		$headerLength = 1 + self::NONCE_LENGTH + self::TAG_LENGTH;
		if (strlen($decoded) <= $headerLength || $decoded[0] !== self::VERSION) {
			return null;
		}

		$nonce = substr($decoded, 1, self::NONCE_LENGTH);
		$tag = substr($decoded, 1 + self::NONCE_LENGTH, self::TAG_LENGTH);
		$ciphertext = substr($decoded, $headerLength);

		$plaintext = openssl_decrypt(
			$ciphertext,
			$this->cipher,
			$this->encryptionKey,
			OPENSSL_RAW_DATA,
			$nonce,
			$tag,
			self::VERSION
		);
		if ($plaintext === false) {
			return null;
		}

		$payload = json_decode($plaintext, true);
		if (! is_array($payload)) {
			return null;
		}

		return ImageRequest::fromArray([
			'path' => $payload['p'] ?? null,
			'template' => $payload['t'] ?? null,
			'options' => $payload['o'] ?? null,
		]);
	}

	public function encrypt(ImageRequest $data): ?string
	{
		$dataPayload = [
			'p' => $data->getSourceFilePath(),
			't' => $data->getTemplate(),
		];
		if ($data->getOptions() !== null) {
			$dataPayload['o'] = $data->getOptions();
		}

		try {
			$plaintext = json_encode(
				$dataPayload,
				JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			);
		} catch (JsonException) {
			return null;
		}

		$nonce = substr(hash_hmac('sha256', $plaintext, $this->ivKey, true), 0, self::NONCE_LENGTH);
		$tag = '';
		$ciphertext = openssl_encrypt(
			$plaintext,
			$this->cipher,
			$this->encryptionKey,
			OPENSSL_RAW_DATA,
			$nonce,
			$tag,
			self::VERSION,
			self::TAG_LENGTH
		);
		if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
			return null;
		}

		$token = base64_encode(self::VERSION . $nonce . $tag . $ciphertext);

		return rtrim(strtr($token, '+/', '-_'), '=');
	}
}
