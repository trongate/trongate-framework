<?php
/**
 * Marks a controller class or controller method as stateless.
 *
 * By default, Trongate starts a PHP session for every controller request.
 * Applying #[Trongate_stateless] to a controller class stops the framework
 * from starting one automatically for every method in that controller
 * (and in any class that extends it); applying it to a method does the same
 * for that method only.
 *
 * Stateless means "don't start a session automatically", not "never allow
 * one": code that needs a session on a stateless route, such as an
 * authentication interceptor, can still call Trongate_session::start().
 *
 * The attribute carries no logic. Trongate_session reads it.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class Trongate_stateless {
}
