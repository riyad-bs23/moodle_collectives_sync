<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Db\UserMap;
use OCA\MoodleCollectivesSync\Db\UserMapMapper;
use OCA\MoodleCollectivesSync\Exception\MappingException;
use OCA\MoodleCollectivesSync\Service\UserResolver;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class UserResolverTest extends TestCase {
    private function user(string $uid, bool $enabled = true): IUser {
        $u = $this->createMock(IUser::class);
        $u->method('getUID')->willReturn($uid);
        $u->method('isEnabled')->willReturn($enabled);
        return $u;
    }

    public function testExistingMappingIsReusedAndTouched(): void {
        $row = new UserMap();
        $row->setNcUid('mdl-4711');
        $mapper = $this->createMock(UserMapMapper::class);
        $mapper->method('findByMoodleUser')->willReturn($row);
        $mapper->expects($this->once())->method('touch')->with($row);

        $users = $this->createMock(IUserManager::class);
        $users->expects($this->never())->method('createUser');

        $resolver = new UserResolver($mapper, $users, new NullLogger(), false);
        $this->assertSame('mdl-4711', $resolver->resolve('http://m', 4711, 'a@b.c', 'A B'));
    }

    public function testProvisionsMdlPrefixedAccountWhenUnmapped(): void {
        $mapper = $this->createMock(UserMapMapper::class);
        $mapper->method('findByMoodleUser')->willReturn(null);
        $mapper->expects($this->once())->method('insertMapping')
               ->with('http://m', 4711, 'mdl-4711', true, 'a@b.c');

        $users = $this->createMock(IUserManager::class);
        $users->method('userExists')->willReturn(false);
        $users->expects($this->once())->method('createUser')
              ->with('mdl-4711', $this->isType('string'))
              ->willReturn($this->user('mdl-4711'));

        $resolver = new UserResolver($mapper, $users, new NullLogger(), false);
        $this->assertSame('mdl-4711', $resolver->resolve('http://m', 4711, 'a@b.c', 'A B'));
    }

    public function testUniquifiesUidOnCollision(): void {
        $mapper = $this->createMock(UserMapMapper::class);
        $mapper->method('findByMoodleUser')->willReturn(null);

        $users = $this->createMock(IUserManager::class);
        $users->method('userExists')->willReturnMap([
            ['mdl-4711', true],
            ['mdl-4711-2', false],
        ]);
        $users->method('createUser')->willReturn($this->user('mdl-4711-2'));

        $resolver = new UserResolver($mapper, $users, new NullLogger(), false);
        $this->assertSame('mdl-4711-2', $resolver->resolve('http://m', 4711, 'a@b.c', 'A B'));
    }

    public function testAdoptsSingleEmailMatchWithoutCreating(): void {
        $mapper = $this->createMock(UserMapMapper::class);
        $mapper->method('findByMoodleUser')->willReturn(null);
        $mapper->expects($this->once())->method('insertMapping')
               ->with('http://m', 88, 'j.smith', false, 'j@uni.edu');

        $users = $this->createMock(IUserManager::class);
        // NOTE: user() must configure isEnabled() => true, since the resolver now
        // filters disabled accounts out before counting matches.
        $users->method('getByEmail')->with('j@uni.edu')->willReturn([$this->user('j.smith')]);
        $users->expects($this->never())->method('createUser');

        $resolver = new UserResolver($mapper, $users, new NullLogger(), true);
        $this->assertSame('j.smith', $resolver->resolve('http://m', 88, 'j@uni.edu', 'J Smith'));
    }

    public function testRefusesToGuessWhenEmailMatchesTwoAccounts(): void {
        $mapper = $this->createMock(UserMapMapper::class);
        $mapper->method('findByMoodleUser')->willReturn(null);

        $users = $this->createMock(IUserManager::class);
        $users->method('getByEmail')->willReturn([$this->user('a'), $this->user('b')]);

        $resolver = new UserResolver($mapper, $users, new NullLogger(), true);
        $this->expectException(MappingException::class);
        $resolver->resolve('http://m', 88, 'shared@uni.edu', 'Shared');
    }

    public function testDisabledAccountsAreNotAdoptedAndDoNotCauseRefusal(): void {
        // A disabled duplicate must be filtered out, leaving exactly one enabled
        // match to adopt — NOT a refusal. And a lone DISABLED match must not be
        // adopted at all, or the student is mapped to an account that cannot log in.
        $enabled = $this->createMock(IUser::class);
        $enabled->method('getUID')->willReturn('j.smith');
        $enabled->method('isEnabled')->willReturn(true);
        $disabled = $this->createMock(IUser::class);
        $disabled->method('getUID')->willReturn('j.smith.old');
        $disabled->method('isEnabled')->willReturn(false);

        $mapper = $this->createMock(UserMapMapper::class);
        $mapper->method('findByMoodleUser')->willReturn(null);
        $mapper->expects($this->once())->method('insertMapping')
               ->with('http://m', 88, 'j.smith', false, 'j@uni.edu');

        $users = $this->createMock(IUserManager::class);
        $users->method('getByEmail')->willReturn([$disabled, $enabled]);
        $users->expects($this->never())->method('createUser');

        $resolver = new UserResolver($mapper, $users, new NullLogger(), true);
        $this->assertSame('j.smith', $resolver->resolve('http://m', 88, 'j@uni.edu', 'J Smith'));
    }

    public function testAdoptedAccountIsNeverModified(): void {
        // The $ours gate is a real safety property: an adopted account belongs to the
        // institution. This test fails if the gate is removed — the earlier version
        // passed only because the IUserManager::get() mock returned null.
        $row = new UserMap();
        $row->setNcUid('j.smith');
        $row->setCreatedByUs(false);          // adopted, NOT ours

        $mapper = $this->createMock(UserMapMapper::class);
        $mapper->method('findByMoodleUser')->willReturn($row);

        $adopted = $this->createMock(IUser::class);
        $adopted->method('getUID')->willReturn('j.smith');
        $adopted->method('getEMailAddress')->willReturn('old@uni.edu');
        $adopted->method('getDisplayName')->willReturn('Old Name');
        $adopted->expects($this->never())->method('setEMailAddress');
        $adopted->expects($this->never())->method('setDisplayName');

        $users = $this->createMock(IUserManager::class);
        $users->method('get')->willReturn($adopted);

        $resolver = new UserResolver($mapper, $users, new NullLogger(), false);
        $this->assertSame('j.smith', $resolver->resolve('http://m', 88, 'new@uni.edu', 'New Name'));
    }

    public function testAccountsWeCreatedDoGetProfileRefreshed(): void {
        // The mirror of the above — otherwise the gate could be implemented as
        // "never refresh anything" and both tests would still pass.
        $row = new UserMap();
        $row->setNcUid('mdl-88');
        $row->setCreatedByUs(true);           // ours

        $mapper = $this->createMock(UserMapMapper::class);
        $mapper->method('findByMoodleUser')->willReturn($row);

        $ours = $this->createMock(IUser::class);
        $ours->method('getUID')->willReturn('mdl-88');
        $ours->method('getEMailAddress')->willReturn('old@uni.edu');
        $ours->method('getDisplayName')->willReturn('Old Name');
        $ours->expects($this->once())->method('setEMailAddress')->with('new@uni.edu');
        $ours->expects($this->once())->method('setDisplayName')->with('New Name');

        $users = $this->createMock(IUserManager::class);
        $users->method('get')->willReturn($ours);

        $resolver = new UserResolver($mapper, $users, new NullLogger(), false);
        $this->assertSame('mdl-88', $resolver->resolve('http://m', 88, 'new@uni.edu', 'New Name'));
    }

    public function testEmailAdoptionIsSkippedWhenDisabled(): void {
        $mapper = $this->createMock(UserMapMapper::class);
        $mapper->method('findByMoodleUser')->willReturn(null);

        $users = $this->createMock(IUserManager::class);
        $users->expects($this->never())->method('getByEmail');
        $users->method('userExists')->willReturn(false);
        $users->method('createUser')->willReturn($this->user('mdl-88'));

        $resolver = new UserResolver($mapper, $users, new NullLogger(), false);
        $this->assertSame('mdl-88', $resolver->resolve('http://m', 88, 'j@uni.edu', 'J'));
    }
}
