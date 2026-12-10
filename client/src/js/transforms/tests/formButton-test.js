/* global jest, test, expect, describe, afterEach, document */
import React from 'react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import UserDocsButton from '../../components/UserDocsButton/UserDocsButton';
import { formButton } from '../formButton';
import { close, getState, registerButton } from '../../state/userDocsStore';

jest.mock('lib/Config', () => ({
  getSection: () => ({ menuTitle: 'Help centre' }),
}));

// Render the props that the form uses, so tests can check what the form received.
// Like the admin Form, put the doc slug on the form element.
// A nested form goes in `fields`, after the button, as it does in the admin Form.
const Original = ({ afterMessages, fields, ...props }) => (
  <div data-userdocs-slug={props.attributes?.['data-userdocs-slug']}>
    <div data-testid="props">{JSON.stringify(props)}</div>
    <div data-testid="after-messages">{afterMessages}</div>
    <div>{fields}</div>
  </div>
);

const Wrapped = formButton(Original);

const getOriginalProps = () => JSON.parse(screen.getByTestId('props').textContent);

afterEach(() => {
  close();
});

describe('formButton()', () => {
  test('adds a button that opens the doc from the form attributes', () => {
    const attributes = { id: 'LinkForm_12', 'data-userdocs-slug': 'links/doc' };
    render(<Wrapped attributes={attributes} />);

    fireEvent.click(screen.getByRole('button', { name: 'Help centre' }));

    expect(getState().slug).toBe('links/doc');
    expect(getState().openerKey).toBe('LinkForm_12:links/doc');
  });

  test('adds the button before the original after messages', () => {
    const attributes = { id: 'LinkForm_12', 'data-userdocs-slug': 'links/doc' };
    render(<Wrapped attributes={attributes} afterMessages={<p data-testid="original-after">After</p>} />);

    const holder = screen.getByRole('button').closest('.userdocs-form-button-holder');
    expect(holder).not.toBeNull();
    expect(holder.nextElementSibling).toBe(screen.getByTestId('original-after'));
  });

  test('passes the original props to the form', () => {
    const attributes = { id: 'LinkForm_12', 'data-userdocs-slug': 'links/doc' };
    render(<Wrapped attributes={attributes} schema={{ name: 'x' }} />);

    expect(getOriginalProps()).toEqual({ attributes, schema: { name: 'x' } });
  });

  test.each([
    ['has no slug', { id: 'LinkForm_12' }],
    ['has an empty slug', { id: 'LinkForm_12', 'data-userdocs-slug': '' }],
    ['has no id', { 'data-userdocs-slug': 'links/doc' }],
    ['has an empty id', { id: '', 'data-userdocs-slug': 'links/doc' }],
  ])('does not add a button if the form %s', (name, attributes) => {
    render(<Wrapped attributes={attributes} afterMessages={<p data-testid="original-after">After</p>} />);

    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.getByTestId('original-after')).not.toBeNull();
    expect(getOriginalProps()).toEqual({ attributes });
  });

  test('does not add a button if the form has no attributes', () => {
    render(<Wrapped />);

    expect(screen.queryByRole('button')).toBeNull();
  });

  describe('with a header button', () => {
    const attributes = { id: 'LinkForm_12', 'data-userdocs-slug': 'links/doc' };
    const registerHeader = (slug) => registerButton(`section:${slug}`, document.createElement('button'), slug, false);

    test('does not add a button if a header button has the same doc', () => {
      const unregister = registerHeader('links/doc');
      render(<Wrapped attributes={attributes} afterMessages={<p data-testid="original-after">After</p>} />);

      expect(screen.queryByRole('button')).toBeNull();
      expect(document.querySelector('.userdocs-form-button-holder')).toBeNull();
      expect(getOriginalProps()).toEqual({ attributes });
      unregister();
    });

    test('adds a button if a header button has another doc', () => {
      const unregister = registerHeader('other/doc');
      render(<Wrapped attributes={attributes} />);

      expect(screen.getByRole('button')).not.toBeNull();
      unregister();
    });

    test('adds a button when the header button is removed', () => {
      const unregister = registerHeader('links/doc');
      render(<Wrapped attributes={attributes} />);

      act(() => unregister());

      expect(screen.getByRole('button')).not.toBeNull();
    });

    test('removes the button when a header button is added', () => {
      render(<Wrapped attributes={attributes} />);
      expect(screen.getByRole('button')).not.toBeNull();

      let unregister;
      act(() => {
        unregister = registerHeader('links/doc');
      });

      expect(screen.queryByRole('button')).toBeNull();
      unregister();
    });
  });

  test('shows only the header button when both render together for the first time', () => {
    render(
      <>
        <UserDocsButton slug="x" buttonKey="section:x" />
        <Wrapped attributes={{ id: 'F_1', 'data-userdocs-slug': 'x' }} />
      </>
    );

    expect(screen.getAllByRole('button')).toHaveLength(1);
  });

  test('does not add a button to a form inside another form for the same doc', () => {
    const inner = <Wrapped attributes={{ id: 'HistoryForm_1', 'data-userdocs-slug': 'files/image' }} />;
    render(<Wrapped attributes={{ id: 'FileForm_1', 'data-userdocs-slug': 'files/image' }} fields={inner} />);

    expect(screen.getAllByRole('button')).toHaveLength(1);
    fireEvent.click(screen.getByRole('button', { name: 'Help centre' }));

    expect(getState().openerKey).toBe('FileForm_1:files/image');
  });

  test('does not add a button to a form inside another form for the same doc when a header button goes away', () => {
    const unregister = registerButton('section:files/image', document.createElement('button'), 'files/image', false);
    const inner = <Wrapped attributes={{ id: 'HistoryForm_1', 'data-userdocs-slug': 'files/image' }} />;
    render(<Wrapped attributes={{ id: 'FileForm_1', 'data-userdocs-slug': 'files/image' }} fields={inner} />);
    expect(screen.queryByRole('button')).toBeNull();

    act(() => unregister());

    expect(screen.getAllByRole('button')).toHaveLength(1);
    fireEvent.click(screen.getByRole('button', { name: 'Help centre' }));
    expect(getState().openerKey).toBe('FileForm_1:files/image');
  });

  test('does not add a button to a form inside a form for another doc inside a form for the same doc', () => {
    const inner = <Wrapped attributes={{ id: 'InnerForm_1', 'data-userdocs-slug': 'files/image' }} />;
    const middle = <Wrapped attributes={{ id: 'MiddleForm_1', 'data-userdocs-slug': 'other/doc' }} fields={inner} />;
    render(<Wrapped attributes={{ id: 'OuterForm_1', 'data-userdocs-slug': 'files/image' }} fields={middle} />);

    expect(screen.getAllByRole('button')).toHaveLength(2);
  });

  test('adds a button to a form inside another form for another doc', () => {
    const inner = <Wrapped attributes={{ id: 'BlockForm_1', 'data-userdocs-slug': 'blocks/doc' }} />;
    render(<Wrapped attributes={{ id: 'EditForm', 'data-userdocs-slug': 'pages/page' }} fields={inner} />);

    expect(screen.getAllByRole('button')).toHaveLength(2);
  });

  test('keeps the buttons of other forms that have the same doc', () => {
    render(
      <>
        <Wrapped attributes={{ id: 'BlockForm_1', 'data-userdocs-slug': 'blocks/doc' }} />
        <Wrapped attributes={{ id: 'BlockForm_2', 'data-userdocs-slug': 'blocks/doc' }} />
      </>
    );

    expect(screen.getAllByRole('button')).toHaveLength(2);
  });
});
