import { SMTPServer } from 'smtp-server';
import { ports } from './environnement.mjs';

// Le pilote reçoit le MIME sans le relayer ni le journaliser. Laravel expose le lien
// du message accepté à la seule session demandeuse, avec le mode fictif explicite.
export function ouvrirCourrier(erreur) {
  const smtp = new SMTPServer({
    name: 'ntanova.test',
    disabledCommands: ['AUTH', 'STARTTLS'],
    disableReverseLookup: true,
    authOptional: true,
    size: 512 * 1024,
    socketTimeout: 10000,
    onRcptTo(dest, _session, suite) {
      suite(
        /^[^@]+@(?:exemple|example)\.test$/i.test(dest.address)
          ? null
          : new Error('Domaine fictif requis.'),
      );
    },
    onData(flux, _session, suite) {
      flux.once('end', () =>
        suite(flux.sizeExceeded ? new Error('Courrier trop volumineux.') : null),
      );
      flux.resume();
    },
  });
  smtp.on('error', erreur);
  smtp.listen(ports.smtp, '127.0.0.1');
  return smtp;
}
