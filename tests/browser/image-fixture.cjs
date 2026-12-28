async function fixtureImage(page) {
  const data = await page.evaluate(() => {
    const canvas = document.createElement('canvas');
    canvas.width = 24;
    canvas.height = 16;
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#2080c0';
    ctx.fillRect(0, 0, 24, 16);
    return canvas.toDataURL('image/png').split(',')[1];
  });
  return { name: 'fixture.png', mimeType: 'image/png', buffer: Buffer.from(data, 'base64') };
}

module.exports = { fixtureImage };
