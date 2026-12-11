// storage-js sends the uploaded file as a multipart part with an EMPTY field name. PHP before 8.3 drops such parts,
// so give the part a name before it leaves the browser. Everything else passes through untouched.
export const backendFetch: typeof fetch = (input, init) => {
  const body = init?.body;
  if (typeof FormData !== 'undefined' && body instanceof FormData && body.has('')) {
    const fd = new FormData();
    body.forEach((value, key) => {
      if (key === '' && typeof value !== 'string') fd.append('file', value, (value as File).name || 'file');
      else fd.append(key, value as string | Blob);
    });
    return fetch(input, { ...init, body: fd });
  }
  return fetch(input, init);
};
