const fs = require('fs');
const env = require('./env');
const { userLogin, removeUser } = require('./wp');

// Remove the test users and their saved sessions.
module.exports = async () => {
  for (const scheme of env.schemes) {
    removeUser(userLogin(scheme));
  }

  fs.rmSync(env.authDir, { recursive: true, force: true });
};
