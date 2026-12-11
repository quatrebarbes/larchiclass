<?php
namespace App;
class A { public function foo() {} }
class B extends A {}
class C extends B {}
class D extends A { public function foo() { parent::foo(); } }
interface Repo { public function save(); }
class EloquentRepo implements Repo { public function save() {} }
abstract class AbsBase { abstract public function handle(); public function run() { $this->handle(); } }
class Impl extends AbsBase { public function handle() {} }
trait T { public function bar() {} }
class U { use T; }
class Callers {
    public function viaC(C $c) { $c->foo(); }
    public function viaB(B $b) { $b->foo(); }
    public function viaA(A $a) { $a->foo(); }
    public function viaD(D $d) { $d->foo(); }
    public function viaRepo(Repo $r) { $r->save(); }
    public function viaU(U $u) { $u->bar(); }
    public function viaImpl(Impl $i) { $i->run(); }
}
interface BaseRepo { public function find(); }
interface UserRepo extends BaseRepo {}
class DbUserRepo implements UserRepo { public function find() { return new class { public function x() {} }; } }
class MidImpl extends AbsBase {}
class LeafImpl extends MidImpl { public function handle() {} }
class Callers2 {
    public function viaUserRepo(UserRepo $r) { $r->find(); }
    public function viaLeaf(LeafImpl $l) { $l->run(); }
    public function viaMid(MidImpl $m) { $m->run(); }
}
// Two-level template method with a sibling, as in real sync actions
abstract class Sync { abstract public function fetch(); public function __invoke() { $this->fetch(); } }
abstract class Pull extends Sync { public function fetch() {} public function __invoke() { parent::__invoke(); } }
class PullHost extends Pull { public function fetch() {} }
class PullOther extends Pull {}
