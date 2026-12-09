<?php

namespace App\Command;

use App\Entity\GalleryImage;
use App\Service\GalleryImageFiles;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Makes the smaller copies of the gallery pictures that don't have them yet (the pages would otherwise make each one
 * on its first view, and that viewer waits). Pictures that have them are skipped, so it can run again.
 */
#[AsCommand(
    name: 'gallery:make-copies',
    description: 'Makes the missing smaller copies of the gallery pictures',
)]
class GalleryMakeCopiesCommand extends Command
{
    private const int BATCH = 100;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly GalleryImageFiles $files,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $repository = $this->entityManager->getRepository(GalleryImage::class);
        $total = $repository->count([]);
        $io->progressStart($total);

        $lastId = 0;
        do {
            /** @var list<GalleryImage> $images */
            $images = $repository->createQueryBuilder('i')
                ->addSelect('o')
                ->join('i.owner', 'o')
                ->where('i.id > :last')
                ->setParameter('last', $lastId)
                ->orderBy('i.id', 'ASC')
                ->setMaxResults(self::BATCH)
                ->getQuery()
                ->getResult();

            foreach ($images as $image) {
                $this->files->makeCopies($image);
                $lastId = $image->getId();
                $io->progressAdvance();
            }
            $this->entityManager->clear();
        } while (\count($images) === self::BATCH);

        $io->progressFinish();
        $io->success(\sprintf('Checked the copies of %d pictures.', $total));

        return Command::SUCCESS;
    }
}
