// Run with: node test/openpgp-pqc.mjs
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const bundlePath = path.resolve(__dirname, '../vendors/openpgp-5/dist/openpgp.js');
const code = fs.readFileSync(bundlePath, 'utf8');

const loadOpenPGP = new Function('window', 'self', `${code}\nreturn openpgp;`);
const openpgp = loadOpenPGP(globalThis, globalThis);

// 1. Verify OpenPGP.js v6 PQC enums exist
assert.equal(openpgp.enums.publicKey.mldsa65Ed25519, 30);
assert.equal(openpgp.enums.publicKey.mlkem768X25519, 35);

// 2. Generate PQC (v6 ML-KEM-768+X25519 + ML-DSA-65+Ed25519) and classical ECC (v4) keys
const pqcPair = await openpgp.generateKey({
	type: 'pqc',
	config: { v6Keys: true },
	userIDs: [{ name: 'Alice PQC', email: 'alice@example.com' }],
	passphrase: 'pqc-password'
});
const eccPair = await openpgp.generateKey({
	type: 'ecc',
	userIDs: [{ name: 'Bob ECC', email: 'bob@example.com' }],
	passphrase: 'ecc-password'
});

const pqcPub = await openpgp.readKey({ armoredKey: pqcPair.publicKey });
const pqcPriv = await openpgp.readKey({ armoredKey: pqcPair.privateKey });
const eccPub = await openpgp.readKey({ armoredKey: eccPair.publicKey });
const eccPriv = await openpgp.readKey({ armoredKey: eccPair.privateKey });

assert.equal(pqcPub.isPrivate(), false);
assert.equal(pqcPriv.isPrivate(), true);
assert.ok(pqcPub.getKeyID().toHex().length >= 16);
assert.ok(pqcPub.getFingerprint().length >= 40);
assert.equal(pqcPub.users[0].userID.email, 'alice@example.com');
assert.ok(await pqcPub.getEncryptionKey());
assert.ok(await pqcPub.getSigningKey());

const decPqcPriv = await openpgp.decryptKey({ privateKey: pqcPriv, passphrase: 'pqc-password' });
const decEccPriv = await openpgp.decryptKey({ privateKey: eccPriv, passphrase: 'ecc-password' });

// 3. Encrypt to both PQC and classical ECC recipients, signed with PQC key (mirroring OpenPGPUserStore)
const encrypted = await openpgp.encrypt({
	message: await openpgp.createMessage({ text: 'Hello mixed PQC + ECC' }),
	encryptionKeys: [pqcPub, eccPub],
	signingKeys: decPqcPriv
});

const msg = await openpgp.readMessage({ armoredMessage: encrypted });
const msgKeyIds = msg.getEncryptionKeyIDs().map(k => k.bytes);
const pqcDecIds = (await pqcPriv.getDecryptionKeys()).map(k => k.getKeyID().bytes);
assert.ok(pqcDecIds.some(b => msgKeyIds.includes(b)), 'PQC decryption key ID mismatch');

const decByPqc = await openpgp.decrypt({
	message: msg,
	verificationKeys: pqcPub,
	decryptionKeys: decPqcPriv,
	format: 'binary'
});
assert.equal(Buffer.from(decByPqc.data).toString('utf8'), 'Hello mixed PQC + ECC');
assert.equal(await decByPqc.signatures[0].verified, true);

const decByEcc = await openpgp.decrypt({
	message: await openpgp.readMessage({ armoredMessage: encrypted }),
	verificationKeys: pqcPub,
	decryptionKeys: decEccPriv,
	format: 'binary'
});
assert.equal(Buffer.from(decByEcc.data).toString('utf8'), 'Hello mixed PQC + ECC');
assert.equal(await decByEcc.signatures[0].verified, true);

// 4. Detached and cleartext signatures with PQC key
const detachedSig = await openpgp.sign({
	message: await openpgp.createMessage({ text: 'Detached PQC body' }),
	signingKeys: decPqcPriv,
	detached: true
});
const detachedVerify = await openpgp.verify({
	message: await openpgp.createMessage({ text: 'Detached PQC body' }),
	verificationKeys: [pqcPub],
	signature: await openpgp.readSignature({ armoredSignature: detachedSig })
});
assert.equal(await detachedVerify.signatures[0].verified, true);

const clearSigned = await openpgp.sign({
	message: await openpgp.createCleartextMessage({ text: 'Cleartext PQC body' }),
	signingKeys: decPqcPriv,
	detached: false
});
const clearVerify = await openpgp.verify({
	message: await openpgp.readCleartextMessage({ cleartextMessage: clearSigned }),
	verificationKeys: [pqcPub]
});
assert.equal(await clearVerify.signatures[0].verified, true);

console.log('openpgp-pqc: ok');
