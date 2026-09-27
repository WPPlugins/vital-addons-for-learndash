<?php
/** Stable read-only services for separate add-ons. @package LMSCrafter\FeaturePack */
namespace LMSCrafter\FeaturePack\Integration;

use LMSCrafter\FeaturePack\Support\ReadOnlyCourseAccess;

defined( 'ABSPATH' ) || exit;

final class PublicApi {
	const API_VERSION = 1;

	/** Build a fresh read-only context so same-request enrollment changes are seen. */
	public static function course_access() {
		return new ReadOnlyCourseAccess();
	}
}
