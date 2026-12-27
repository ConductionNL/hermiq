<?php

/**
 * Hermiq CustomToolDefinition
 *
 * Checks and normalises what an admin sends for a custom tool.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\CustomTool
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/custom-tools/spec.md#requirement-an-organisation-admin-can-define-a-custom-tool-without-code-req-custool-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\CustomTool;

use InvalidArgumentException;

/**
 * The shape of a custom tool: a slug, a name, a description the model reads,
 * an input schema of simple types, what it changes, and a target that is an
 * OpenRegister flow or an endpoint of a system connected through integriq.
 *
 * @spec openspec/specs/custom-tools/spec.md#requirement-an-organisation-admin-can-define-a-custom-tool-without-code-req-custool-001
 */
final class CustomToolDefinition {

	/**
	 * The input types a custom tool may take. Nested objects and arrays are refused.
	 *
	 * @var list<string>
	 */
	public const INPUT_TYPES = ['string', 'number', 'integer', 'boolean'];

	/**
	 * What a tool may change, from nothing to irreversibly.
	 *
	 * @var list<string>
	 */
	public const CHANGES = ['no', 'yes', 'irreversible'];

	/**
	 * The HTTP methods an integriq target may use.
	 *
	 * @var list<string>
	 */
	public const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

	/**
	 * The methods that carry a body, and so can hand a workflow its result address.
	 *
	 * @var list<string>
	 */
	public const BODY_METHODS = ['POST', 'PUT', 'PATCH'];

	/**
	 * The longest deadline a waiting tool may set, in hours (HandoffService::MAX_DEADLINE_HOURS).
	 */
	public const MAX_DEADLINE_HOURS = 168;

	/**
	 * Check a payload and return the stored fields.
	 *
	 * @param array<string, mixed> $payload What the admin sent.
	 *
	 * @return array<string, mixed> slug, name, description, inputSchema, changesData, target and enabled.
	 *
	 * @throws InvalidArgumentException Naming the field that is wrong.
	 *
	 * @spec openspec/specs/custom-tools/spec.md#requirement-an-organisation-admin-can-define-a-custom-tool-without-code-req-custool-001
	 */
	public static function normalise(array $payload): array {
		$slug = self::text(payload: $payload, field: 'slug');
		if (preg_match('/^[a-z0-9_]{3,40}$/', $slug) !== 1) {
			throw new InvalidArgumentException('slug: use 3 to 40 lowercase letters, digits or underscores');
		}

		return array_merge(
			['slug' => $slug],
			self::labels(payload: $payload),
			[
				'inputSchema' => self::inputSchema(raw: ($payload['inputSchema'] ?? ['type' => 'object', 'properties' => []])),
				'changesData' => self::changesMode(payload: $payload),
				'target' => (new CustomToolTarget())->normalise(raw: ($payload['target'] ?? null)),
				'enabled' => ($payload['enabled'] ?? true) !== false,
			]
		);
	}//end normalise()

	/**
	 * The name and description of a tool, each bounded.
	 *
	 * @param array<string, mixed> $payload The payload as sent.
	 *
	 * @return array{name: string, description: string}
	 *
	 * @throws InvalidArgumentException When either text is missing or too long.
	 */
	private static function labels(array $payload): array {
		return [
			'name' => self::boundedText(payload: $payload, field: 'name', max: 80, message: 'name: give a name of at most 80 characters'),
			'description' => self::boundedText(
				payload: $payload,
				field: 'description',
				max: 2000,
				message: 'description: describe what the tool does, in at most 2000 characters'
			),
		];
	}//end labels()

	/**
	 * Whether the tool changes data, one of the known modes.
	 *
	 * @param array<string, mixed> $payload The payload as sent.
	 *
	 * @return string The mode.
	 *
	 * @throws InvalidArgumentException When the mode is not a known one.
	 */
	private static function changesMode(array $payload): string {
		$changes = (string)($payload['changesData'] ?? 'no');
		if (in_array($changes, self::CHANGES, true) === false) {
			throw new InvalidArgumentException('changesData: must be one of ' . implode(', ', self::CHANGES));
		}

		return $changes;
	}//end changesMode()

	/**
	 * A required text field of 1 to $max characters.
	 *
	 * @param array<string, mixed> $payload The payload as sent.
	 * @param string               $field   The field name.
	 * @param int                  $max     The longest accepted length.
	 * @param string               $message The refusal message.
	 *
	 * @return string The text.
	 *
	 * @throws InvalidArgumentException When the text is empty or too long.
	 */
	private static function boundedText(array $payload, string $field, int $max, string $message): string {
		$text = self::text(payload: $payload, field: $field);
		if (preg_match('/^.{1,' . $max . '}$/su', $text) !== 1) {
			throw new InvalidArgumentException($message);
		}

		return $text;
	}//end boundedText()

	/**
	 * The input schema: an object of simple, named properties.
	 *
	 * @param mixed $raw The input schema as sent.
	 *
	 * @return array{type: string, properties: array<string, array<string, mixed>>, required: list<string>}
	 *
	 * @throws InvalidArgumentException When a property is not a simple type.
	 */
	private static function inputSchema(mixed $raw): array {
		if (is_array($raw) === false || ($raw['type'] ?? 'object') !== 'object') {
			throw new InvalidArgumentException('inputSchema: must be an object schema');
		}

		$properties = ($raw['properties'] ?? []);
		if (is_array($properties) === false) {
			throw new InvalidArgumentException('inputSchema.properties: must be an object');
		}

		$clean = [];
		foreach ($properties as $name => $property) {
			$clean[(string)$name] = self::input(name: (string)$name, property: $property);
		}

		return ['type' => 'object', 'properties' => $clean, 'required' => self::required(raw: ($raw['required'] ?? []), inputs: $clean)];
	}//end inputSchema()

	/**
	 * The required inputs: a list naming only declared inputs, without repeats.
	 *
	 * @param mixed                               $raw    The required list as sent.
	 * @param array<string, array<string, mixed>> $inputs The checked inputs.
	 *
	 * @return list<string>
	 *
	 * @throws InvalidArgumentException When it is not a list of declared input names.
	 */
	private static function required(mixed $raw, array $inputs): array {
		if (is_array($raw) === false || array_is_list($raw) === false) {
			throw new InvalidArgumentException('inputSchema.required: must be a list of input names');
		}

		foreach ($raw as $name) {
			if (self::isInputName(name: $name, inputs: $inputs) === false) {
				throw new InvalidArgumentException('inputSchema.required: ' . (string)json_encode($name) . ' is not one of the inputs');
			}
		}

		return array_values(array_unique($raw));
	}//end required()

	/**
	 * Whether a required entry names one of the declared inputs.
	 *
	 * @param mixed                $name   The required entry.
	 * @param array<string, mixed> $inputs The declared inputs, by name.
	 *
	 * @return bool
	 */
	private static function isInputName(mixed $name, array $inputs): bool {
		return is_string($name) === true && isset($inputs[$name]) === true;
	}//end isInputName()

	/**
	 * One input: a simple type, a string enum, and an optional description.
	 *
	 * @param string $name     The input name.
	 * @param mixed  $property Its schema as sent.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws InvalidArgumentException When it is not a simple type.
	 */
	private static function input(string $name, mixed $property): array {
		if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $name) !== 1) {
			throw new InvalidArgumentException('inputSchema.properties: ' . $name . ' is not a valid input name');
		}

		$type = self::propertyType(property: $property);
		if (in_array($type, self::INPUT_TYPES, true) === false) {
			throw new InvalidArgumentException('inputSchema.properties.' . $name . ': the type must be one of ' . implode(', ', self::INPUT_TYPES));
		}

		$clean = ['type' => $type];
		if (isset($property['description']) === true) {
			$clean['description'] = (string)$property['description'];
		}

		if (isset($property['enum']) === true) {
			$clean['enum'] = self::enum(name: $name, type: $type, enum: $property['enum']);
		}

		return $clean;
	}//end input()

	/**
	 * A property's declared type, '' for a property that is not an array.
	 *
	 * @param mixed $property The property as sent.
	 *
	 * @return string The type.
	 */
	private static function propertyType(mixed $property): string {
		if (is_array($property) === false) {
			return '';
		}

		return (string)($property['type'] ?? '');
	}//end propertyType()

	/**
	 * An input's enum: a non-empty list of strings, allowed on a string input only.
	 *
	 * @param string $name The input name.
	 * @param string $type The input's type.
	 * @param mixed  $enum The enum as sent.
	 *
	 * @return list<string>
	 *
	 * @throws InvalidArgumentException When it is not a non-empty list of strings on a string input.
	 */
	private static function enum(string $name, string $type, mixed $enum): array {
		if ($type !== 'string' || is_array($enum) === false || $enum === [] || count(array_filter($enum, 'is_string')) !== count($enum)) {
			throw new InvalidArgumentException('inputSchema.properties.' . $name . ': an enum is a non-empty list of strings on a string input');
		}

		return array_values($enum);
	}//end enum()

	/**
	 * A trimmed text field, or an empty string.
	 *
	 * @param array<string, mixed> $payload The payload.
	 * @param string               $field   The field.
	 *
	 * @return string
	 */
	private static function text(array $payload, string $field): string {
		$value = ($payload[$field] ?? '');
		if (is_string($value) === false) {
			return '';
		}

		return trim($value);
	}//end text()
}//end class
