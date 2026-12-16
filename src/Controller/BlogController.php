<?php

namespace App\Controller;

use App\Entity\Author;
use App\Entity\BlogPost;
use App\Repository\BlogPostRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
class BlogController extends AbstractController
{
    public function __construct(
        private readonly BlogPostRepository $blogPosts,
    ) {
    }

    #[Route('/blog', name: 'blog', methods: ['GET'])]
    public function showPosts(#[CurrentUser] Author $author): Response
    {
        return $this->render('blog/index.html.twig', [
            'author' => $author,
            'blog_posts_all' => $this->blogPosts->findBy([], ['id' => 'DESC']),
        ]);
    }

    #[Route('/newPost', name: 'postblog', methods: ['POST'])]
    public function addPost(Request $request, #[CurrentUser] Author $author): Response
    {
        $form = $request->getPayload();

        if (!$this->isCsrfTokenValid('new_post', $form->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $title = trim($form->getString('title'));
        if ('' === $title) {
            $this->addFlash('error', 'A post needs a title.');

            return $this->redirectToRoute('blog');
        }

        $now = new \DateTimeImmutable();
        $this->blogPosts->save(
            (new BlogPost())
                ->setTitle($title)
                ->setDescription(trim($form->getString('description')))
                ->setBody(trim($form->getString('body')))
                ->setSlug('slug')
                ->setAuthor($author)
                ->setCreateAt($now)
                ->setUpdatedAt($now)
        );

        return $this->redirectToRoute('blog');
    }
}
