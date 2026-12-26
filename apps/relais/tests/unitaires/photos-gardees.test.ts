import Dexie from 'dexie';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { base } from '@/db/base-locale';
import { fichierDeLaPhoto, type FicheLocale } from '@/domain/fiche';

/** Une fiche telle que l'ancienne application la gardait : la photo en `Blob`. */
async function telephoneDAvant(...fiches: Record<string, unknown>[]) {
  base.close();
  await Dexie.delete('ntanova-relais');
  const ancienne = new Dexie('ntanova-relais');
  ancienne.version(4).stores({ fiches: 'id, etat, creeeLe, type', memoire: 'cle', erreurs: 'id' });
  await ancienne.table('fiches').bulkPut(fiches);
  ancienne.close();
}
const photo = (id: string, octets: number[]) => ({
  id,
  role: 'signboard',
  mime: 'image/jpeg',
  blob: new Blob([new Uint8Array(octets)], { type: 'image/jpeg' }),
  envoyee: false,
});
const lue = async (id: string) => (await base.fiches.get(id)) as FicheLocale;
const octetsDe = (contenu: ArrayBuffer | null) => contenu && [...new Uint8Array(contenu)];

// Safari ne relit plus un `Blob` gardé dans IndexedDB dès que sa ligne est réécrite : la photo d'une fiche hors ligne
// ne partait plus après une réouverture. Les octets, eux, se relisent toujours.
describe('les photos gardées dans le téléphone', () => {
  afterEach(() => vi.restoreAllMocks());

  it('une fiche en attente passe en octets à l’ouverture, et son aperçu se refait', async () => {
    await telephoneDAvant({ id: 'f1', etat: 'a_envoyer', photos: [photo('p1', [1, 2, 3])] });
    await base.open();
    const [p] = (await lue('f1')).photos;
    expect(octetsDe(p!.contenu)).toEqual([1, 2, 3]);
    expect(p!.blob).toBeUndefined();
    const fichier = fichierDeLaPhoto(p!)!;
    expect([fichier.type, fichier.size]).toEqual(['image/jpeg', 3]);
  });

  it('une photo qui ne se lit pas reste là, et se relit à l’ouverture suivante', async () => {
    await telephoneDAvant({ id: 'f1', etat: 'a_envoyer', photos: [photo('p1', [4, 5])] });
    const panne = vi
      .spyOn(Blob.prototype, 'arrayBuffer')
      .mockRejectedValue(new DOMException('illisible', 'NotFoundError'));
    await base.open();
    expect((await lue('f1')).photos[0]!.blob).toBeInstanceOf(Blob);
    panne.mockRestore();
    base.close();
    await base.open();
    expect(octetsDe((await lue('f1')).photos[0]!.contenu)).toEqual([4, 5]);
  });

  it('une fiche refusée par le téléphone faute de lire sa photo repart, les autres refus restent', async () => {
    const refus = (code: string) => ({ code, message: 'x', etape: 'photo', le: '2026-12-26' });
    await telephoneDAvant(
      { id: 'f1', etat: 'refusee', rejet: refus('photo_illisible'), photos: [photo('p1', [1])] },
      { id: 'f2', etat: 'refusee', rejet: refus('42501'), photos: [photo('p2', [1])] },
    );
    await base.open();
    expect(await lue('f1')).toMatchObject({ etat: 'a_envoyer', rejet: null });
    expect(await lue('f2')).toMatchObject({ etat: 'refusee', rejet: { code: '42501' } });
  });
});
