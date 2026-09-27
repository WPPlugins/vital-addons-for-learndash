<?php
/**
 * Immutable module metadata.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules;

defined( 'ABSPATH' ) || exit;

final class ModuleDefinition {
	/** @var string */
	private $id;
	/** @var string */
	private $title;
	/** @var string */
	private $description;
	/** @var string */
	private $category;
	/** @var string */
	private $category_label;
	/** @var string */
	private $class_name;
	/** @var bool */
	private $implemented;
	/** @var array */
	private $dependencies;
	/** @var array */
	private $settings_schema;
	/** @var string */
	private $risk;
	/** @var string */
	private $docs;
	/** @var string */
	private $setup_requirement;

	/**
	 * @param array $definition Definition data.
	 */
	public function __construct( array $definition ) {
		$this->id                = (string) $definition['id'];
		$this->title             = (string) $definition['title'];
		$this->description       = (string) $definition['description'];
		$this->category          = (string) $definition['category'];
		$this->category_label    = (string) $definition['category_label'];
		$this->class_name        = isset( $definition['class'] ) ? (string) $definition['class'] : '';
		$this->implemented       = ! empty( $definition['implemented'] );
		$this->dependencies      = isset( $definition['dependencies'] ) ? (array) $definition['dependencies'] : array();
		$this->settings_schema   = isset( $definition['settings'] ) ? (array) $definition['settings'] : array();
		$this->risk              = isset( $definition['risk'] ) ? (string) $definition['risk'] : 'medium';
		$this->docs              = isset( $definition['docs'] ) ? (string) $definition['docs'] : $this->description;
		$this->setup_requirement = isset( $definition['setup_requirement'] ) ? (string) $definition['setup_requirement'] : 'required';
	}

	public function id() {
		return $this->id; }
	public function title() {
		return $this->title; }
	public function description() {
		return $this->description; }
	public function category() {
		return $this->category; }
	public function category_label() {
		return $this->category_label; }
	public function class_name() {
		return $this->class_name; }
	public function is_implemented() {
		return $this->implemented; }
	public function dependencies() {
		return $this->dependencies; }
	public function settings_schema() {
		return $this->settings_schema; }
	public function risk() {
		return $this->risk; }
	public function docs() {
		return $this->docs; }
	public function setup_requirement() {
		return $this->setup_requirement; }
}
