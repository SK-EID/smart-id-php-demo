<?php

namespace App\DataFixtures;

use App\Entity\Author;
use App\Entity\BlogPost;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

class AppFixtures extends Fixture
{
    public function load(ObjectManager $manager): void
    {
        $author = (new Author())
            ->setName('John Doe')
            ->setTitle('Developer')
            ->setUsername('sample-author')
            ->setCompany('The Writing Company')
            ->setShortBio('John writes about PHP.')
            ->setPhone('070000000');
        $manager->persist($author);

        $now = new \DateTimeImmutable();
        $blogPost = (new BlogPost())
            ->setTitle('John Doe Jr')
            ->setSlug('first-post')
            ->setDescription('My dad is an awesome developer. He taught me PHP :D')
            ->setBody('I luv PHP')
            ->setCreateAt($now)
            ->setUpdatedAt($now)
            ->setAuthor($author);
        $manager->persist($blogPost);

        $manager->flush();
    }
}
